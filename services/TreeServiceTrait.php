<?php

declare(strict_types=1);

namespace common\treeModule\services;

use common\NestedSetsCore\claude\NestedSetsColumnMap;
use common\NestedSetsCore\claude\NestedSetsRepository;
use common\NestedSetsCore\claude\NestedSetsService;
use common\treeModule\entities\Node;
use common\treeModule\forms\TreeNodeFormInterface;
use DomainException;
use Throwable;
use Yii;
use yii\db\ActiveRecord;

/**
 * Trait для сервисов управления деревом
 *
 * Предоставляет готовые реализации CRUD операций для Nested Sets деревьев.
 * Требует реализации abstract методов для создания/редактирования сущностей.
 *
 * Все операции с деревом выполняются через NestedSetsService/NestedSetsRepository
 * вместо behavior-методов на AR-модели.
 *
 * getNestedSetsService() собирается автоматически из getModelClass() и createColumnMap().
 * Для нестандартных колонок — переопределите createColumnMap().
 * Для полного контроля — переопределите getNestedSetsService() целиком.
 *
 * Использование:
 * ```php
 * class MenuService implements TreeServiceInterface
 * {
 *     use TreeServiceTrait;
 *
 *     protected function getModelClass(): string { return Menu::class; }
 *     protected function createEntity(TreeNodeFormInterface $form): Node { ... }
 *     protected function updateEntity(Node $node, TreeNodeFormInterface $form): Node { ... }
 *     public function getNode(int $nodeId): Node { ... }
 * }
 * ```
 */
trait TreeServiceTrait
{
    /** @var NestedSetsService|null Кеш экземпляра NestedSetsService */
    private ?NestedSetsService $nestedSetsService = null;

    /**
     * Получить класс AR модели
     *
     * @return class-string<Node>
     */
    abstract protected function getModelClass(): string;

    /**
     * Создать сущность из формы (бизнес-логика создания)
     *
     * Вызывается внутри транзакции до добавления в дерево.
     * Должен создать новый экземпляр сущности через статический метод create().
     *
     * @param TreeNodeFormInterface $form Валидированная форма
     * @return Node Новая сущность (еще не сохраненная в БД)
     */
    abstract protected function createEntity(TreeNodeFormInterface $form): Node;

    /**
     * Обновить сущность из формы (бизнес-логика обновления)
     *
     * Вызывается внутри транзакции.
     * Должен вызвать метод edit() на существующей сущности.
     *
     * @param Node $node Существующая сущность
     * @param TreeNodeFormInterface $form Валидированная форма
     * @return Node Обновленная сущность
     */
    abstract protected function updateEntity(Node $node, TreeNodeFormInterface $form): Node;

    /**
     * Получить узел по ID (из репозитория)
     *
     * @param int $nodeId ID узла
     * @return Node Найденный узел
     * @throws DomainException Если узел не найден
     */
    abstract public function getNode(int $nodeId): Node;

    /**
     * Получить сконфигурированный NestedSetsService
     *
     * Собирается автоматически из getModelClass() и createColumnMap().
     * Кешируется на время жизни сервиса.
     * Переопределите для нестандартной конфигурации.
     *
     * @return NestedSetsService
     */
    protected function getNestedSetsService(): NestedSetsService
    {
        if ($this->nestedSetsService === null) {
            $columns = $this->createColumnMap();
            $repo = new NestedSetsRepository($this->getModelClass(), $columns, Yii::$app->db);
            $this->nestedSetsService = new NestedSetsService($repo);
        }
        return $this->nestedSetsService;
    }

    /**
     * Создать маппинг колонок дерева
     *
     * Дефолтные значения покрывают стандартную схему (lft, rgt, depth, tree, sort_order).
     * Переопределите если таблица использует другие имена колонок.
     *
     * @return NestedSetsColumnMap
     */
    protected function createColumnMap(): NestedSetsColumnMap
    {
        return new NestedSetsColumnMap('lft', 'rgt', 'depth', 'tree', 'sort_order');
    }

    /**
     * Получить репозиторий NestedSets
     *
     * @return NestedSetsRepository
     */
    public function getRepository(): NestedSetsRepository
    {
        return $this->getNestedSetsService()->getRepository();
    }

    /**
     * Извлечь доменные атрибуты из AR-модели, исключая инфраструктурные колонки дерева
     *
     * @param Node $node AR-модель
     * @return array Атрибуты без id, lft, rgt, depth, tree, sort_order
     */
    protected function extractNodeAttributes(Node $node): array
    {
        $columns = $this->getRepository()->getColumns();

        $excludeKeys = array_filter([
            'id',
            $columns->getLeftAttribute(),
            $columns->getRightAttribute(),
            $columns->getDepthAttribute(),
            $columns->getTreeAttribute(),
            $columns->getSortAttribute(),
        ]);

        $attributes = $node->getAttributes();

        foreach ($excludeKeys as $key) {
            unset($attributes[$key]);
        }

        return $attributes;
    }

    /**
     * Создать узел из формы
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

            // Создаем сущность через abstract метод
            $node = $this->createEntity($form);

            // Извлекаем доменные атрибуты
            $attrs = $this->extractNodeAttributes($node);

            // Сохраняем в дереве
            $parentId = $form->getParentId();
            if ($parentId === null || $parentId === 0) {
                // Создаем новый root
                $id = $nsService->createRoot($attrs);
            } else {
                // Добавляем как child к указанному родителю
                $parent = $nsRepo->findOne($parentId);
                if (!$parent) {
                    throw new DomainException("Parent node not found: {$parentId}");
                }
                $id = $nsService->appendTo($parent, $attrs);
            }

            // Загружаем из БД готовую запись
            /** @var Node $result */
            $result = $nsRepo->findOne($id);
            if (!$result) {
                throw new \RuntimeException("Failed to load created node: {$id}");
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
     */
    public function updateNode(TreeNodeFormInterface $form): Node
    {
        if (!$form->validate()) {
            throw new DomainException('Form validation failed: ' . json_encode($form->getErrors()));
        }

        $nodeId = $form->nodeId;
        if ($nodeId === null) {
            throw new \InvalidArgumentException('Node ID is required for update');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $node = $this->getNode($nodeId);

            // Обновляем через abstract метод
            $node = $this->updateEntity($node, $form);

            if (!$node->save()) {
                throw new \RuntimeException('Failed to save node: ' . json_encode($node->errors));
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
     */
    public function deleteNode(int $nodeId, string $mode = 'subtree'): void
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $nsService = $this->getNestedSetsService();
            $nsRepo = $nsService->getRepository();
            $node = $this->getNode($nodeId);

            if ($mode === 'subtree') {
                // Удалить узел с потомками
                $nsService->deleteWithChildren($node);
            } else {
                // Режим reparent - переместить потомков к родителю
                if ($nsRepo->isRoot($node)) {
                    // Если удаляется root, делаем детей новыми root'ами
                    $children = $nsRepo->findChildren($node);
                    foreach ($children as $child) {
                        $nsService->makeRoot($child);
                    }
                    // Перечитываем узел, т.к. его lft/rgt изменились
                    $node = $this->getNode($nodeId);
                    // Удаляем оставшийся пустой корень
                    $nsService->deleteWithChildren($node);
                    // Нормализуем sort_order
                    if ($nsRepo->getColumns()->hasSortableRoots()) {
                        $nsRepo->reindexRootSort();
                    }
                } else {
                    // Не корневой — NestedSetsCore автоматически «поднимает» дочерних к родителю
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
     */
    public function moveNode(
        int $nodeId,
        ?int $targetParentId,
        string $position,
        ?int $referenceId = null
    ): Node {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $nsService = $this->getNestedSetsService();
            $nsRepo = $nsService->getRepository();
            $node = $this->getNode($nodeId);

            if ($position === 'inside') {
                // Перемещение внутрь targetParent
                if ($targetParentId === null || $targetParentId === 0) {
                    // Делаем root
                    $nsService->makeRoot($node);
                    // Назначаем sort_order = max + 1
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
                // Перемещение before/after reference
                if ($referenceId === null) {
                    throw new \InvalidArgumentException('referenceId is required for before/after position');
                }

                /** @var Node $reference */
                $reference = $nsRepo->findOne($referenceId);
                if (!$reference) {
                    throw new DomainException("Reference node not found: {$referenceId}");
                }

                // Проверяем, являются ли ОБА узла корнями с сортировкой
                $bothRoots = $nsRepo->isRoot($node)
                    && $nsRepo->isRoot($reference)
                    && $nsRepo->getColumns()->hasSortableRoots();

                if ($bothRoots) {
                    // Сортировка корней через sort_order без перестройки lft/rgt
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

            // Обновляем данные узла из БД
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
     * Переключить статус узла
     */
    public function toggleStatus(int $nodeId): Node
    {
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $node = $this->getNode($nodeId);
            $node->status = $node->status ? 0 : 1;

            if (!$node->save()) {
                throw new \RuntimeException('Failed to toggle status: ' . json_encode($node->errors));
            }

            $transaction->commit();
            return $node;

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Переместить корень перед другим корнем в порядке сортировки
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
     */
    public function reindexRoots(): void
    {
        $this->getNestedSetsService()->reindexRoots();
    }

    /**
     * Получить путь от корня до узла (breadcrumbs)
     *
     * @param int|string $nodeId
     * @return array
     */
    protected function getPath($nodeId): array
    {
        $node = $this->getNode($nodeId);
        $nsRepo = $this->getRepository();

        return $nsRepo->findParents($node);
    }

    /**
     * Проверить, является ли узел потомком другого узла
     *
     * @param int|string $nodeId ID проверяемого узла
     * @param int|string $ancestorId ID предполагаемого предка
     * @return bool
     */
    protected function isDescendantOf($nodeId, $ancestorId): bool
    {
        $node = $this->getNode($nodeId);
        $ancestor = $this->getNode($ancestorId);
        $nsRepo = $this->getRepository();

        return $nsRepo->isChildOf($node, $ancestor);
    }

    /**
     * Сохранить узел в дерево
     *
     * @param ActiveRecord $node
     * @param null $parentId ID родителя (null = root)
     * @return int ID созданного узла
     * @throws Throwable
     */
    protected function saveAsTreeNode(ActiveRecord $node, $parentId = null): int
    {
        $nsService = $this->getNestedSetsService();
        $nsRepo = $nsService->getRepository();

        /** @var Node $node */
        $attrs = $this->extractNodeAttributes($node);

        if ($parentId !== null) {
            $parent = $this->getNode($parentId);
            return $nsService->appendTo($parent, $attrs);
        }

        return $nsService->createRoot($attrs);
    }

    /**
     * Получить все корневые узлы
     *
     * @return array
     */
    protected function getRoots(): array
    {
        return $this->getRepository()->findRoots();
    }

    /**
     * Проверить, можно ли переместить узел в target
     *
     * @param int $nodeId
     * @param int $targetId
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

        // Нельзя переместить в самого себя или своего потомка
        return !$nsRepo->isChildOf($target, $node);
    }
}
