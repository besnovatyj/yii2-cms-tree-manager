<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager;

use Closure;
use Besnovatyj\NestedSets\NestedSetsColumnMap;
use Besnovatyj\NestedSets\NestedSetsRepository;
use Besnovatyj\NestedSets\NestedSetsService;
use Besnovatyj\TreeManager\Manager\entities\Node;
use Besnovatyj\TreeManager\Manager\forms\TreeNodeFormInterface;
use Besnovatyj\TreeManager\Manager\services\TreeServiceInterface;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\ActiveRecord;

/**
 * TreeManager — единый фасад для управления Nested Sets деревом
 *
 * Конкретный класс (не трейт, не абстрактный), полностью конфигурируемый через конструктор.
 * Заменяет TreeServiceTrait и per-module Service/Repository классы.
 *
 * Модуль не создаёт свой сервис — он конфигурирует TreeManager в DI-контейнере:
 *
 * ```php
 * // config/container.php
 * return [
 *     'singletons' => [
 *         'blog.tree.manager' => [
 *             'class' => TreeManager::class,
 *             '__construct()' => [
 *                 'modelClass' => Taxonomy::class,
 *                 'entityFactory' => function (TreeNodeFormInterface $form): Taxonomy {
 *                     return Taxonomy::create($form->name, $form->slug, ...);
 *                 },
 *                 'entityUpdater' => function (Node $node, TreeNodeFormInterface $form): Node {
 *                     $node->edit($form->name, $form->slug, ...);
 *                     return $node;
 *                 },
 *             ],
 *         ],
 *     ],
 * ];
 * ```
 */
class TreeManager implements TreeServiceInterface
{
    /** @var NestedSetsService|null Кеш экземпляра NestedSetsService */
    private ?NestedSetsService $nestedSetsService = null;

    /**
     * @param class-string<Node> $modelClass AR-класс сущности дерева
     * @param Closure $entityFactory Фабрика создания сущности: fn(TreeNodeFormInterface $form): Node
     * @param Closure $entityUpdater Обновление сущности: fn(Node $node, TreeNodeFormInterface $form): Node
     * @param NestedSetsColumnMap|null $columnMap Маппинг колонок (null = стандартный: lft, rgt, depth, tree, sort_order)
     * @param Closure|null $deleteGuard Проверка перед удалением: fn(Node $node): void — бросает DomainException если нельзя
     */
    public function __construct(
        private readonly string $modelClass,
        private readonly Closure $entityFactory,
        private readonly Closure $entityUpdater,
        private readonly ?NestedSetsColumnMap $columnMap = null,
        private readonly ?Closure $deleteGuard = null,
    ) {
    }

    // =========================================================================
    // Доступ к NestedSets
    // =========================================================================

    /**
     * Получить сконфигурированный NestedSetsService
     *
     * Собирается автоматически из modelClass и columnMap.
     * Кешируется на время жизни менеджера.
     *
     * @return NestedSetsService
     */
    public function getNestedSetsService(): NestedSetsService
    {
        if ($this->nestedSetsService === null) {
            $columns = $this->columnMap ?? new NestedSetsColumnMap('lft', 'rgt', 'depth', 'tree', 'sort_order');
            $repo = new NestedSetsRepository($this->modelClass, $columns, Yii::$app->db);
            $this->nestedSetsService = new NestedSetsService($repo);
        }
        return $this->nestedSetsService;
    }

    /**
     * Получить репозиторий NestedSets для чтения данных дерева
     *
     * @return NestedSetsRepository
     */
    public function getRepository(): NestedSetsRepository
    {
        return $this->getNestedSetsService()->getRepository();
    }

    /**
     * Полная проверка целостности дерева
     * ({@see \Besnovatyj\NestedSets\NestedSetsRepository::checkIntegrity()})
     *
     * @return string[] Список проблем; пустой массив — дерево целостно
     */
    public function checkIntegrity(): array
    {
        return $this->getNestedSetsService()->checkIntegrity();
    }

    /**
     * Получить класс модели
     *
     * @return class-string<Node>
     */
    public function getModelClass(): string
    {
        return $this->modelClass;
    }

    // =========================================================================
    // CRUD операции
    // =========================================================================

    /**
     * Получить узел по ID
     *
     * @param int $nodeId ID узла
     * @return Node Найденный узел
     * @throws DomainException Если узел не найден
     */
    public function getNode(int $nodeId): Node
    {
        /** @var Node|null $node */
        $node = ($this->modelClass)::findOne($nodeId);
        if (!$node) {
            throw new DomainException("Узел не найден: {$nodeId}");
        }
        return $node;
    }

    /**
     * Создать узел из формы
     *
     * @param TreeNodeFormInterface $form Форма с данными
     * @return Node Созданный узел
     * @throws DomainException Если валидация не прошла или родитель не найден
     */
    public function createNode(TreeNodeFormInterface $form): Node
    {
        if (!$form->validate()) {
            throw new DomainException('Form validation failed: ' . json_encode($form->getErrors()));
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $nsService = $this->getNestedSetsService();
            $nsRepo = $nsService->getRepository();

            // Создаём сущность через фабрику
            /** @var Node $node */
            $node = ($this->entityFactory)($form);

            // Сохраняем в дереве
            $parentId = $form->parentId;
            if ($parentId === null || $parentId === 0) {
                $id = $nsService->createRoot($node);
            } else {
                $parent = $nsRepo->findOne($parentId);
                if (!$parent) {
                    throw new DomainException("Parent node not found: {$parentId}");
                }
                $id = $nsService->appendTo($parent, $node);
            }

            /** @var Node $result */
            $result = $nsRepo->findOne($id);
            if (!$result) {
                throw new RuntimeException("Failed to load created node: {$id}");
            }

            $transaction->commit();
            return $result;

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Обновить узел из формы
     *
     * @param TreeNodeFormInterface $form Форма с данными (nodeId обязателен)
     * @return Node Обновлённый узел
     * @throws DomainException Если валидация не прошла
     * @throws InvalidArgumentException Если не указан ID узла
     */
    public function updateNode(TreeNodeFormInterface $form): Node
    {
        if (!$form->validate()) {
            throw new DomainException('Form validation failed: ' . json_encode($form->getErrors()));
        }

        $nodeId = $form->nodeId;
        if ($nodeId === null) {
            throw new InvalidArgumentException('Node ID is required for update');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $node = $this->getNode((int)$nodeId);

            // Обновляем через updater
            /** @var Node $node */
            $node = ($this->entityUpdater)($node, $form);

            if (!$node->save()) {
                throw new RuntimeException('Failed to save node: ' . json_encode($node->errors));
            }

            $transaction->commit();
            return $node;

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Удалить узел
     *
     * @param int $nodeId ID удаляемого узла
     * @param string $mode Режим: 'subtree' (с потомками) или 'reparent' (потомков к родителю)
     * @throws DomainException Если узел не найден или удаление заблокировано deleteGuard
     */
    public function deleteNode(int $nodeId, string $mode = 'subtree'): void
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $nsService = $this->getNestedSetsService();
            $nsRepo = $nsService->getRepository();
            $node = $this->getNode($nodeId);

            // Проверка через deleteGuard (если настроен)
            if ($this->deleteGuard !== null) {
                ($this->deleteGuard)($node);
            }

            if ($mode === 'subtree') {
                $nsService->deleteWithChildren($node);
            } else {
                // Режим reparent
                if ($nsRepo->isRoot($node)) {
                    $children = $nsRepo->findChildren($node);
                    foreach ($children as $child) {
                        $nsService->makeRoot($child);
                    }
                    // Перечитываем узел, т.к. его lft/rgt изменились
                    $node = $this->getNode($nodeId);
                    $nsService->deleteWithChildren($node);
                    // Нормализуем sort_order
                    if ($nsRepo->getColumns()->hasSortableRoots()) {
                        $nsRepo->reindexRootSort();
                    }
                } else {
                    $nsService->deletePromotingChildren($node);
                }
            }

            $transaction->commit();

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Переместить узел
     *
     * @param int $nodeId ID перемещаемого узла
     * @param int|null $targetParentId ID целевого родителя (null = сделать root)
     * @param string $position Позиция: 'inside', 'before', 'after'
     * @param int|null $referenceId ID узла-ориентира (для before/after)
     * @return Node Перемещённый узел
     */
    public function moveNode(
        int    $nodeId,
        ?int   $targetParentId,
        string $position,
        ?int   $referenceId = null
    ): Node {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $nsService = $this->getNestedSetsService();
            $nsRepo = $nsService->getRepository();
            $node = $this->getNode($nodeId);

            if ($position === 'inside') {
                if ($targetParentId === null || $targetParentId === 0) {
                    $nsService->makeRoot($node);
                    if ($nsRepo->getColumns()->hasSortableRoots()) {
                        /** @var Node $refreshed */
                        $refreshed = $nsRepo->findOne($nodeId);
                        $maxSort = $nsRepo->getMaxRootSort();
                        $nsRepo->updateRootSort($refreshed, $maxSort);
                    }
                } else {
                    /** @var Node $parent */
                    $parent = $nsRepo->findOne($targetParentId);
                    if (!$parent) {
                        throw new DomainException("Target parent not found: {$targetParentId}");
                    }
                    $nsService->moveAppendTo($node, $parent);
                }
            } else {
                if ($referenceId === null) {
                    throw new InvalidArgumentException('referenceId is required for before/after position');
                }

                /** @var Node $reference */
                $reference = $nsRepo->findOne($referenceId);
                if (!$reference) {
                    throw new DomainException("Reference node not found: {$referenceId}");
                }

                $bothRoots = $nsRepo->isRoot($node)
                    && $nsRepo->isRoot($reference)
                    && $nsRepo->getColumns()->hasSortableRoots();

                if ($bothRoots) {
                    if ($position === 'before') {
                        $nsService->moveRootBefore($node, $reference);
                    } else {
                        $nsService->moveRootAfter($node, $reference);
                    }
                } else {
                    if ($position === 'before') {
                        $nsService->moveBefore($node, $reference);
                    } else {
                        $nsService->moveAfter($node, $reference);
                    }
                }
            }

            /** @var Node $result */
            $result = $nsRepo->findOne($nodeId);
            if (!$result) {
                throw new DomainException("Node not found after move: {$nodeId}");
            }

            $transaction->commit();
            return $result;

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Переключить статус узла (0 ↔ 1)
     *
     * @param int $nodeId ID узла
     * @return Node Узел с обновлённым статусом
     */
    public function toggleStatus(int $nodeId): Node
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $node = $this->getNode($nodeId);
            $node->status = $node->status ? 0 : 1;

            if (!$node->save()) {
                throw new RuntimeException('Failed to toggle status: ' . json_encode($node->errors));
            }

            $transaction->commit();
            return $node;

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    // =========================================================================
    // Сортировка корней
    // =========================================================================

    /**
     * Переместить корень перед другим корнем в порядке сортировки
     *
     * @throws Throwable
     */
    public function moveRootBefore(int $rootId, int $targetRootId): void
    {
        $nsService = $this->getNestedSetsService();
        $nsRepo = $nsService->getRepository();

        $root = $nsRepo->findOne($rootId);
        if (!$root) {
            throw new DomainException("Root node not found: {$rootId}");
        }

        $target = $nsRepo->findOne($targetRootId);
        if (!$target) {
            throw new DomainException("Target root node not found: {$targetRootId}");
        }

        $nsService->moveRootBefore($root, $target);
    }

    /**
     * Переместить корень после другого корня в порядке сортировки
     *
     * @throws Throwable
     */
    public function moveRootAfter(int $rootId, int $targetRootId): void
    {
        $nsService = $this->getNestedSetsService();
        $nsRepo = $nsService->getRepository();

        $root = $nsRepo->findOne($rootId);
        if (!$root) {
            throw new DomainException("Root node not found: {$rootId}");
        }

        $target = $nsRepo->findOne($targetRootId);
        if (!$target) {
            throw new DomainException("Target root node not found: {$targetRootId}");
        }

        $nsService->moveRootAfter($root, $target);
    }

    /**
     * Переместить корень на конкретную позицию (1-based)
     *
     * @throws Throwable
     */
    public function moveRootToPosition(int $rootId, int $position): void
    {
        $nsService = $this->getNestedSetsService();
        $nsRepo = $nsService->getRepository();

        $root = $nsRepo->findOne($rootId);
        if (!$root) {
            throw new DomainException("Root node not found: {$rootId}");
        }

        $nsService->moveRootToPosition($root, $position);
    }

    /**
     * Нормализовать sort_order всех корней (1, 2, 3, ...)
     *
     * @throws Throwable
     */
    public function reindexRoots(): void
    {
        $this->getNestedSetsService()->reindexRoots();
    }

    // =========================================================================
    // Вспомогательные методы
    // =========================================================================

    /**
     * Проверить, можно ли переместить узел в target
     *
     * @param int $nodeId ID перемещаемого узла
     * @param int $targetId ID целевого узла
     * @return bool
     */
    public function canMoveHere(int $nodeId, int $targetId): bool
    {
        if ($nodeId === $targetId) {
            return false;
        }

        $node = $this->getNode($nodeId);
        $target = $this->getNode($targetId);
        $nsRepo = $this->getRepository();

        return !$nsRepo->isChildOf($target, $node);
    }
}
