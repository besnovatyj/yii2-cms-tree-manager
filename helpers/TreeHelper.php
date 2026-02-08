<?php

declare(strict_types=1);

namespace common\treeModule\helpers;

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
     * @param ActiveRecord $node
     * @return array
     */
    public static function getDescendantIds(ActiveRecord $node): array
    {
        $modelClass = get_class($node);

        return $modelClass::find()
            ->andWhere(['>', 'lft', $node->getAttribute('lft')])
            ->andWhere(['<', 'rgt', $node->getAttribute('rgt')])
            ->andWhere(['tree' => $node->getAttribute('tree')])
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
                    return !($node->getAttribute('lft') >= $excludeNode->getAttribute('lft')
                        && $node->getAttribute('rgt') <= $excludeNode->getAttribute('rgt')
                        && $node->getAttribute('tree') === $excludeNode->getAttribute('tree'));
                });
            }
        }

        $dropdown = [];
        foreach ($nodes as $node) {
            $indent = str_repeat('—', (int)$node->getAttribute('depth'));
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
        $lftValues = array_map(fn($n) => $n->getAttribute('lft'), $nodes);
        if (count($lftValues) !== count(array_unique($lftValues))) {
            $errors[] = 'Duplicate lft values found';
        }

        // Проверка 2: Нет дублирующихся rgt
        $rgtValues = array_map(fn($n) => $n->getAttribute('rgt'), $nodes);
        if (count($rgtValues) !== count(array_unique($rgtValues))) {
            $errors[] = 'Duplicate rgt values found';
        }

        // Проверка 3: lft < rgt для каждого узла
        foreach ($nodes as $node) {
            if ($node->getAttribute('lft') >= $node->getAttribute('rgt')) {
                $errors[] = "Node {$node->id}: lft >= rgt ({$node->getAttribute('lft')} >= {$node->getAttribute('rgt')})";
            }
        }

        // Проверка 4: Корректность вложенности (rgt - lft = 2 * count(descendants) + 1)
        foreach ($nodes as $node) {
            $descendants = $modelClass::find()
                ->andWhere(['>', 'lft', $node->getAttribute('lft')])
                ->andWhere(['<', 'rgt', $node->getAttribute('rgt')])
                ->andWhere(['tree' => $node->getAttribute('tree')])
                ->count();

            $expectedSpan = 2 * $descendants + 1;
            $actualSpan = $node->getAttribute('rgt') - $node->getAttribute('lft') + 1;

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
     * @param ActiveRecord $node
     * @param string $labelAttribute Атрибут для label
     * @param callable|null $urlCallback Callback для генерации URL: function($node): string
     * @return array [['label' => '...', 'url' => '...'], ...]
     */
    public static function getBreadcrumbs(
        ActiveRecord $node,
        string $labelAttribute = 'name',
        ?callable $urlCallback = null
    ): array {
        $modelClass = get_class($node);

        // Получаем предков через прямой запрос
        $parents = $modelClass::find()
            ->andWhere(['<', 'lft', $node->getAttribute('lft')])
            ->andWhere(['>', 'rgt', $node->getAttribute('rgt')])
            ->andWhere(['tree' => $node->getAttribute('tree')])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        $path = array_merge($parents, [$node]);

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
     * @param ActiveRecord $node Перемещаемый узел
     * @param ActiveRecord|null $target Целевой узел (null = root)
     * @return bool
     */
    public static function canMoveTo(ActiveRecord $node, ?ActiveRecord $target): bool
    {
        // Нельзя переместить в себя
        if ($target && $node->id === $target->id) {
            return false;
        }

        // Нельзя переместить в своего потомка
        if ($target
            && $target->getAttribute('lft') > $node->getAttribute('lft')
            && $target->getAttribute('rgt') < $node->getAttribute('rgt')
            && $target->getAttribute('tree') === $node->getAttribute('tree')
        ) {
            return false;
        }

        return true;
    }
}
