<?php

declare(strict_types=1);

namespace common\treeModule\helpers;

use paulzi\nestedsets\NestedSetsBehavior;
use yii\db\ActiveRecord;

/**
 * TreeHelper - вспомогательные статические методы для работы с деревьями
 */
class TreeHelper
{
    /**
     * Построить иерархический массив из плоского (по lft/rgt)
     *
     * @param array $nodes Плоский массив узлов (должен быть отсортирован по lft)
     * @param string $idKey Ключ для ID
     * @param string $parentKey Ключ для parentId
     * @param string $childrenKey Ключ для children
     * @return array
     */
    public static function buildHierarchy(
        array $nodes,
        string $idKey = 'id',
        string $parentKey = 'parentId',
        string $childrenKey = 'children'
    ): array {
        $tree = [];
        $lookup = [];

        // Индексируем узлы по ID и добавляем пустой массив children
        foreach ($nodes as $node) {
            $node[$childrenKey] = [];
            $lookup[$node[$idKey]] = $node;
        }

        // Строим иерархию
        foreach ($lookup as $id => $node) {
            if ($node[$parentKey] === null || !isset($lookup[$node[$parentKey]])) {
                // Корневой узел
                $tree[] = &$lookup[$id];
            } else {
                // Добавляем к родителю
                $lookup[$node[$parentKey]][$childrenKey][] = &$lookup[$id];
            }
        }

        return $tree;
    }

    /**
     * Преобразовать иерархический массив в плоский
     *
     * @param array $tree Иерархический массив
     * @param string $childrenKey Ключ для children
     * @return array
     */
    public static function flattenHierarchy(array $tree, string $childrenKey = 'children'): array
    {
        $flat = [];

        $flatten = function ($nodes) use (&$flatten, &$flat, $childrenKey) {
            foreach ($nodes as $node) {
                $children = $node[$childrenKey] ?? [];
                unset($node[$childrenKey]); // Убираем children из результата
                $flat[] = $node;

                if (!empty($children)) {
                    $flatten($children);
                }
            }
        };

        $flatten($tree);

        return $flat;
    }

    /**
     * Получить список ID всех потомков узла
     *
     * @param ActiveRecord|NestedSetsBehavior $node
     * @return array
     */
    public static function getDescendantIds(ActiveRecord $node): array
    {
        $modelClass = get_class($node);

        return $modelClass::find()
            ->andWhere(['>', 'lft', $node->lft])
            ->andWhere(['<', 'rgt', $node->rgt])
            ->andWhere(['tree' => $node->tree])
            ->select(['id'])
            ->column();
    }

    /**
     * Получить dropdown список для выбора родителя
     *
     * @param string $modelClass AR класс
     * @param int|string|null $excludeNodeId ID узла, который нужно исключить (вместе с потомками)
     * @param string $labelAttribute Атрибут для label
     * @param int|null $treeId ID дерева (для multi-tree)
     * @return array [id => label]
     */
    public static function getParentDropdown(
        string $modelClass,
        $excludeNodeId = null,
        string $labelAttribute = 'name',
        ?int $treeId = null
    ): array {
        $query = $modelClass::find()->orderBy(['lft' => SORT_ASC]);

        if ($treeId !== null) {
            $query->andWhere(['tree' => $treeId]);
        }

        $nodes = $query->all();

        // Если нужно исключить узел и его потомков
        if ($excludeNodeId !== null) {
            $excludeNode = $modelClass::findOne($excludeNodeId);
            if ($excludeNode) {
                $nodes = array_filter($nodes, function ($node) use ($excludeNode) {
                    // Исключаем сам узел и всех его потомков
                    return !($node->lft >= $excludeNode->lft && $node->rgt <= $excludeNode->rgt && $node->tree === $excludeNode->tree);
                });
            }
        }

        $dropdown = [];
        foreach ($nodes as $node) {
            $indent = str_repeat('—', $node->depth);
            $dropdown[$node->id] = $indent . ' ' . $node->{$labelAttribute};
        }

        return $dropdown;
    }

    /**
     * Валидация целостности дерева
     *
     * @param string $modelClass AR класс
     * @param int|null $treeId ID дерева (для multi-tree)
     * @return array ['isValid' => bool, 'errors' => array]
     */
    public static function validateTreeIntegrity(string $modelClass, ?int $treeId = null): array
    {
        $errors = [];

        $query = $modelClass::find();
        if ($treeId !== null) {
            $query->andWhere(['tree' => $treeId]);
        }

        $nodes = $query->orderBy(['lft' => SORT_ASC])->all();

        if (empty($nodes)) {
            return ['isValid' => true, 'errors' => []];
        }

        // Проверка 1: Нет дублирующихся lft
        $lftValues = array_map(fn($n) => $n->lft, $nodes);
        if (count($lftValues) !== count(array_unique($lftValues))) {
            $errors[] = 'Duplicate lft values found';
        }

        // Проверка 2: Нет дублирующихся rgt
        $rgtValues = array_map(fn($n) => $n->rgt, $nodes);
        if (count($rgtValues) !== count(array_unique($rgtValues))) {
            $errors[] = 'Duplicate rgt values found';
        }

        // Проверка 3: lft < rgt для каждого узла
        foreach ($nodes as $node) {
            if ($node->lft >= $node->rgt) {
                $errors[] = "Node {$node->id}: lft >= rgt ({$node->lft} >= {$node->rgt})";
            }
        }

        // Проверка 4: Корректность вложенности (rgt - lft = 2 * count(descendants) + 1)
        foreach ($nodes as $node) {
            $descendants = $modelClass::find()
                ->andWhere(['>', 'lft', $node->lft])
                ->andWhere(['<', 'rgt', $node->rgt])
                ->andWhere(['tree' => $node->tree])
                ->count();

            $expectedSpan = 2 * $descendants + 1;
            $actualSpan = $node->rgt - $node->lft + 1;

            if ($expectedSpan !== $actualSpan) {
                $errors[] = "Node {$node->id}: invalid span (expected {$expectedSpan}, got {$actualSpan})";
            }
        }

        return [
            'isValid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Получить breadcrumbs для узла
     *
     * @param ActiveRecord|NestedSetsBehavior $node
     * @param string $labelAttribute Атрибут для label
     * @param string $urlCallback Callback для генерации URL: function($node): string
     * @return array [['label' => '...', 'url' => '...'], ...]
     */
    public static function getBreadcrumbs(
        ActiveRecord $node,
        string $labelAttribute = 'name',
        ?callable $urlCallback = null
    ): array {
        $path = $node->parents()->all();
        $path[] = $node;

        $breadcrumbs = [];
        foreach ($path as $item) {
            $crumb = ['label' => $item->{$labelAttribute}];

            if ($urlCallback !== null) {
                $crumb['url'] = call_user_func($urlCallback, $item);
            }

            $breadcrumbs[] = $crumb;
        }

        return $breadcrumbs;
    }

    /**
     * Экспорт дерева в JSON
     *
     * @param string $modelClass AR класс
     * @param int|null $treeId ID дерева
     * @param array $attributes Список атрибутов для экспорта
     * @return string JSON
     */
    public static function exportToJson(
        string $modelClass,
        ?int $treeId = null,
        array $attributes = []
    ): string {
        $query = $modelClass::find()->orderBy(['lft' => SORT_ASC]);

        if ($treeId !== null) {
            $query->andWhere(['tree' => $treeId]);
        }

        $nodes = $query->all();

        $data = array_map(function ($node) use ($attributes) {
            if (empty($attributes)) {
                return $node->attributes;
            }

            $item = [];
            foreach ($attributes as $attr) {
                $item[$attr] = $node->{$attr};
            }
            return $item;
        }, $nodes);

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * Проверить, можно ли переместить узел в target
     *
     * @param ActiveRecord|NestedSetsBehavior $node Перемещаемый узел
     * @param ActiveRecord|NestedSetsBehavior|null $target Целевой узел (null = root)
     * @return bool
     */
    public static function canMoveTo(ActiveRecord $node, ?ActiveRecord $target): bool
    {
        // Нельзя переместить в себя
        if ($target && $node->id === $target->id) {
            return false;
        }

        // Нельзя переместить в своего потомка
        if ($target && $target->lft > $node->lft && $target->rgt < $node->rgt && $target->tree === $node->tree) {
            return false;
        }

        return true;
    }
}
