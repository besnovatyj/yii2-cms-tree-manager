<?php

declare(strict_types=1);

namespace common\treeModule\services;

use paulzi\nestedsets\NestedSetsBehavior;
use yii\db\ActiveRecord;

/**
 * TreeServiceTrait - вспомогательные методы для работы с Nested Sets в сервисах
 *
 * Использование:
 * ```php
 * class MenuService
 * {
 *     use TreeServiceTrait;
 *
 *     protected function getTreeModelClass(): string
 *     {
 *         return Menu::class;
 *     }
 *
 *     public function createMenuItem(string $name, string $url, ?int $parentId = null): Menu
 *     {
 *         $menu = Menu::createMenuItem($name, $url, 1);
 *         $this->saveAsTreeNode($menu, $parentId);
 *         return $menu;
 *     }
 * }
 * ```
 */
trait TreeServiceTrait
{
    /**
     * Получить класс модели для дерева
     *
     * @return class-string<ActiveRecord|NestedSetsBehavior>
     */
    abstract protected function getTreeModelClass(): string;

    /**
     * Сохранить узел в дерево
     *
     * @param ActiveRecord|NestedSetsBehavior $node
     * @param int|string|null $parentId ID родителя (null = root)
     * @return ActiveRecord
     */
    protected function saveAsTreeNode(ActiveRecord $node, $parentId = null): ActiveRecord
    {
        if ($parentId !== null) {
            $modelClass = $this->getTreeModelClass();
            $parent = $modelClass::findOne($parentId);

            if (!$parent) {
                throw new \InvalidArgumentException("Parent node with ID {$parentId} not found");
            }

            return $node->appendTo($parent);
        }

        return $node->makeRoot();
    }

    /**
     * Переместить узел в новую позицию
     *
     * @param int|string $nodeId ID перемещаемого узла
     * @param int|string|null $targetParentId ID нового родителя (null = root)
     * @param string $position Позиция: 'inside', 'before', 'after'
     * @param int|string|null $referenceId ID узла-ориентира для before/after
     * @return ActiveRecord
     */
    protected function moveNode(
        $nodeId,
        $targetParentId = null,
        string $position = 'inside',
        $referenceId = null
    ): ActiveRecord
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            throw new \InvalidArgumentException("Node with ID {$nodeId} not found");
        }

        if ($position === 'inside') {
            if ($targetParentId === null) {
                return $node->makeRoot();
            }

            $parent = $modelClass::findOne($targetParentId);
            if (!$parent) {
                throw new \InvalidArgumentException("Parent node with ID {$targetParentId} not found");
            }

            return $node->appendTo($parent);
        }

        if ($referenceId === null) {
            throw new \InvalidArgumentException('referenceId is required for before/after position');
        }

        $reference = $modelClass::findOne($referenceId);
        if (!$reference) {
            throw new \InvalidArgumentException("Reference node with ID {$referenceId} not found");
        }

        if ($position === 'before') {
            return $node->insertBefore($reference);
        }

        return $node->insertAfter($reference);
    }

    /**
     * Удалить узел и всех его потомков
     *
     * @param int|string $nodeId
     * @return bool
     */
    protected function deleteNode($nodeId): bool
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            throw new \InvalidArgumentException("Node with ID {$nodeId} not found");
        }

        return (bool) $node->delete();
    }

    /**
     * Получить всех потомков узла
     *
     * @param int|string $nodeId
     * @param int|null $depth Максимальная глубина (null = все)
     * @return array
     */
    protected function getDescendants($nodeId, ?int $depth = null): array
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            return [];
        }

        return $node->descendants($depth)->all();
    }

    /**
     * Получить прямых потомков узла (children)
     *
     * @param int|string $nodeId
     * @return array
     */
    protected function getChildren($nodeId): array
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            return [];
        }

        return $node->children(1)->all();
    }

    /**
     * Получить все корневые узлы
     *
     * @return array
     */
    protected function getRoots(): array
    {
        $modelClass = $this->getTreeModelClass();

        return $modelClass::find()
            ->andWhere(['depth' => 0])
            ->orderBy(['tree' => SORT_ASC, 'lft' => SORT_ASC])
            ->all();
    }

    /**
     * Получить путь от корня до узла (breadcrumbs)
     *
     * @param int|string $nodeId
     * @return array
     */
    protected function getPath($nodeId): array
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            return [];
        }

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
        $modelClass = $this->getTreeModelClass();

        $node = $modelClass::findOne($nodeId);
        $ancestor = $modelClass::findOne($ancestorId);

        if (!$node || !$ancestor) {
            return false;
        }

        // Проверяем lft/rgt
        return $node->lft > $ancestor->lft
            && $node->rgt < $ancestor->rgt
            && $node->tree === $ancestor->tree;
    }

    /**
     * Переместить узел вверх (уменьшить lft)
     *
     * @param int|string $nodeId
     * @return ActiveRecord
     */
    protected function moveUp($nodeId): ActiveRecord
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            return false;
        }

        $prev = $node->prev()->one();
        if (!$prev) {
            return false; // Уже первый
        }

        return $node->insertBefore($prev);
    }

    /**
     * Переместить узел вниз (увеличить lft)
     *
     * @param int|string $nodeId
     * @return ActiveRecord
     */
    protected function moveDown($nodeId): ActiveRecord
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            return false;
        }

        $next = $node->next()->one();
        if (!$next) {
            return false; // Уже последний
        }

        return $node->insertAfter($next);
    }

    /**
     * Получить уровень вложенности узла
     *
     * @param int|string $nodeId
     * @return int|null
     */
    protected function getNodeDepth($nodeId): ?int
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        return $node ? $node->depth : null;
    }

    /**
     * Проверить, является ли узел корневым
     *
     * @param int|string $nodeId
     * @return bool
     */
    protected function isRoot($nodeId): bool
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        return $node && $node->depth === 0;
    }

    /**
     * Проверить, есть ли у узла дети
     *
     * @param int|string $nodeId
     * @return bool
     */
    protected function hasChildren($nodeId): bool
    {
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($nodeId);

        if (!$node) {
            return false;
        }

        return ($node->rgt - $node->lft) > 1;
    }
}
