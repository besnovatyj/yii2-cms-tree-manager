<?php

declare(strict_types=1);

namespace common\treeModule\services;

use common\treeModule\entities\Node;
use common\treeModule\forms\TreeNodeFormInterface;
use DomainException;
use paulzi\nestedsets\NestedSetsBehavior;
use Yii;
use yii\db\ActiveRecord;

/**
 * Trait для сервисов управления деревом
 *
 * Предоставляет готовые реализации CRUD операций для Nested Sets деревьев.
 * Требует реализации abstract методов для создания/редактирования сущностей.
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
     * Создать узел из формы
     */
    public function createNode(TreeNodeFormInterface $form): Node
    {
        if (!$form->validate()) {
            throw new DomainException('Form validation failed: ' . json_encode($form->getErrors()));
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Создаем сущность через abstract метод
            $node = $this->createEntity($form);

            // Сохраняем в дереве
            $parentId = $form->getParentId();
            if ($parentId === null || $parentId === 0) {
                // Создаем новый root
                $node->makeRoot();
            } else {
                // Добавляем как child к указанному родителю
                $modelClass = $this->getModelClass();
                /** @var Node $parent */
                $parent = $modelClass::findOne($parentId);
                if (!$parent) {
                    throw new DomainException("Parent node not found: {$parentId}");
                }
                $node->appendTo($parent);
            }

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
     * Обновить узел из формы
     */
    public function updateNode(TreeNodeFormInterface $form): Node
    {
        if (!$form->validate()) {
            throw new DomainException('Form validation failed: ' . json_encode($form->getErrors()));
        }

        $nodeId = $form->getNodeId();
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
            $node = $this->getNode($nodeId);

            if ($mode === 'subtree') {
                // Удалить узел с потомками
                $node->deleteWithChildren();
            } else {
                // Режим reparent - переместить потомков к родителю
                $children = $node->children()->all();
                foreach ($children as $child) {
                    if ($node->isRoot()) {
                        // Если удаляется root, делаем детей новыми root'ами
                        $child->makeRoot();
                    } else {
                        // Иначе присоединяем к родителю удаляемого узла
                        $child->appendTo($node->parent);
                    }
                    $child->save();
                }
                $node->delete();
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
            $node = $this->getNode($nodeId);
            $modelClass = $this->getModelClass();

            if ($position === 'inside') {
                // Перемещение внутрь targetParent
                if ($targetParentId === null || $targetParentId === 0) {
                    // Делаем root
                    $node->makeRoot();
                } else {
                    /** @var Node $parent */
                    $parent = $modelClass::findOne($targetParentId);
                    if (!$parent) {
                        throw new DomainException("Target parent not found: {$targetParentId}");
                    }
                    $node->appendTo($parent);
                }
            } else {
                // Перемещение before/after reference
                if ($referenceId === null) {
                    throw new \InvalidArgumentException('referenceId is required for before/after position');
                }

                /** @var Node $reference */
                $reference = $modelClass::findOne($referenceId);
                if (!$reference) {
                    throw new DomainException("Reference node not found: {$referenceId}");
                }

                if ($position === 'before') {
                    $node->insertBefore($reference);
                } else {
                    $node->insertAfter($reference);
                }
            }

            $node->save();
            $node->refresh();

            $transaction->commit();
            return $node;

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
     * Получить путь от корня до узла (breadcrumbs)
     *
     * @param int|string $nodeId
     * @return array
     */
    protected function getPath($nodeId): array
    {
        $node = $this->getNode($nodeId);

        return $node->parents()->all();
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

        // Проверяем lft/rgt
        return $node->lft > $ancestor->lft
            && $node->rgt < $ancestor->rgt
            && $node->tree === $ancestor->tree;
    }

    /**
     * Сохранить узел в дерево
     *
     * @param ActiveRecord $node
     * @param null $parentId ID родителя (null = root)
     * @return ActiveRecord
     */
    protected function saveAsTreeNode(ActiveRecord $node, $parentId = null): ActiveRecord
    {
        if ($parentId !== null) {
            $parent = $this->getNode($parentId);
            return $node->appendTo($parent);
        }

        return $node->makeRoot();
    }

    /**
     * Получить все корневые узлы
     *
     * @return array
     */
    protected function getRoots(): array
    {
        $modelClass = $this->getModelClass();

        return $modelClass::find()
            ->andWhere(['depth' => 0])
            ->orderBy(['tree' => SORT_ASC, 'lft' => SORT_ASC])
            ->all();
    }

    public function canMoveHere(int $nodeId, int $targetId): bool
    {
        // Нельзя переместить в самого себя или своего потомка
        return !$this->isDescendantOf($targetId, $nodeId) && $nodeId !== $targetId;
    }
}
