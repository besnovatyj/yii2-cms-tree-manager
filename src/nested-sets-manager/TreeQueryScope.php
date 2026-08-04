<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager;

use Besnovatyj\NestedSets\NestedSetsColumnMap;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * TreeQueryScope — единый класс для всех read-запросов к дереву
 *
 * Заменяет:
 * - NestedSetsDropdownTrait (dropdown-списки)
 * - TreeHelper (статические утилиты: getDescendantIds, getBreadcrumbs, buildHierarchy, validateIntegrity)
 * - Per-module CategoryQuery классы (существовавшие только ради dropdownTree())
 *
 * Каждый модуль конфигурирует TreeQueryScope в DI-контейнере:
 *
 * ```php
 * // config/container.php
 * 'person.tree.scope' => [
 *     'class' => TreeQueryScope::class,
 *     '__construct()' => [Category::class],
 * ],
 *
 * // В read-модели:
 * class PersonReadRepository {
 *     public function __construct(private TreeQueryScope $treeScope) {}
 *
 *     public function getAllByCategory(Category $category): DataProviderInterface {
 *         $ids = $this->treeScope->descendantIds($category, andSelf: true);
 *         return new ActiveDataProvider([
 *             'query' => Person::find()->andWhere(['category_id' => $ids]),
 *         ]);
 *     }
 * }
 * ```
 */
class TreeQueryScope
{
    private readonly string $leftAttr;
    private readonly string $rightAttr;
    private readonly string $depthAttr;
    private readonly ?string $treeAttr;
    private readonly ?string $sortAttr;

    /**
     * @param class-string<ActiveRecord> $modelClass AR-класс сущности дерева
     * @param NestedSetsColumnMap|null $columnMap Маппинг колонок (null = стандартный)
     */
    public function __construct(
        private readonly string $modelClass,
        ?NestedSetsColumnMap $columnMap = null,
    ) {
        $columns = $columnMap ?? new NestedSetsColumnMap('lft', 'rgt', 'depth', 'tree', 'sort_order');
        $this->leftAttr = $columns->getLeftAttribute();
        $this->rightAttr = $columns->getRightAttribute();
        $this->depthAttr = $columns->getDepthAttribute();
        $this->treeAttr = $columns->getTreeAttribute();
        $this->sortAttr = $columns->getSortAttribute();
    }

    // =========================================================================
    // Запросы, возвращающие ActiveQuery (можно чейнить)
    // =========================================================================

    /**
     * Запрос всех потомков узла
     *
     * @param ActiveRecord $node Узел
     * @param bool $andSelf Включать сам узел
     * @return ActiveQuery
     */
    public function descendantsQuery(ActiveRecord $node, bool $andSelf = false): ActiveQuery
    {
        $query = ($this->modelClass)::find();

        if ($andSelf) {
            $query->andWhere(['>=', $this->leftAttr, $node->getAttribute($this->leftAttr)]);
            $query->andWhere(['<=', $this->rightAttr, $node->getAttribute($this->rightAttr)]);
        } else {
            $query->andWhere(['>', $this->leftAttr, $node->getAttribute($this->leftAttr)]);
            $query->andWhere(['<', $this->rightAttr, $node->getAttribute($this->rightAttr)]);
        }

        $this->applyTreeCondition($query, $node);

        return $query->orderBy([$this->leftAttr => SORT_ASC]);
    }

    /**
     * Запрос прямых потомков (только 1 уровень)
     *
     * @param ActiveRecord $node Узел
     * @return ActiveQuery
     */
    public function childrenQuery(ActiveRecord $node): ActiveQuery
    {
        return $this->descendantsQuery($node)
            ->andWhere([$this->depthAttr => $node->getAttribute($this->depthAttr) + 1]);
    }

    /**
     * Запрос предков (от корня к текущему узлу)
     *
     * @param ActiveRecord $node Узел
     * @param bool $andSelf Включать сам узел
     * @return ActiveQuery
     */
    public function parentsQuery(ActiveRecord $node, bool $andSelf = false): ActiveQuery
    {
        $query = ($this->modelClass)::find();

        if ($andSelf) {
            $query->andWhere(['<=', $this->leftAttr, $node->getAttribute($this->leftAttr)]);
            $query->andWhere(['>=', $this->rightAttr, $node->getAttribute($this->rightAttr)]);
        } else {
            $query->andWhere(['<', $this->leftAttr, $node->getAttribute($this->leftAttr)]);
            $query->andWhere(['>', $this->rightAttr, $node->getAttribute($this->rightAttr)]);
        }

        $this->applyTreeCondition($query, $node);

        return $query->orderBy([$this->leftAttr => SORT_ASC]);
    }

    /**
     * Запрос корневых узлов
     *
     * @return ActiveQuery
     */
    public function rootsQuery(): ActiveQuery
    {
        $query = ($this->modelClass)::find()
            ->andWhere([$this->depthAttr => 0]);

        $orderBy = [];
        if ($this->sortAttr !== null) {
            $orderBy[$this->sortAttr] = SORT_ASC;
        }
        $orderBy[$this->leftAttr] = SORT_ASC;

        return $query->orderBy($orderBy);
    }

    /**
     * Запрос листовых узлов (без потомков)
     *
     * @param ActiveRecord $node Узел (получить листья внутри поддерева)
     * @return ActiveQuery
     */
    public function leavesQuery(ActiveRecord $node): ActiveQuery
    {
        $lft = $this->leftAttr;
        $rgt = $this->rightAttr;

        return $this->descendantsQuery($node)
            ->andWhere("[[{$rgt}]] - [[{$lft}]] = 1");
    }

    // =========================================================================
    // Shortcuts: возвращают массивы ID
    // =========================================================================

    /**
     * ID всех потомков узла
     *
     * @param ActiveRecord $node Узел
     * @param bool $andSelf Включать ID самого узла
     * @return array<int>
     */
    public function descendantIds(ActiveRecord $node, bool $andSelf = false): array
    {
        return $this->descendantsQuery($node, $andSelf)->select(['id'])->column();
    }

    /**
     * ID прямых потомков узла
     *
     * @param ActiveRecord $node Узел
     * @return array<int>
     */
    public function childIds(ActiveRecord $node): array
    {
        return $this->childrenQuery($node)->select(['id'])->column();
    }

    // =========================================================================
    // Предикаты
    // =========================================================================

    /**
     * Является ли узел корневым
     *
     * @param ActiveRecord $node Узел
     * @return bool
     */
    public function isRoot(ActiveRecord $node): bool
    {
        return (int)$node->getAttribute($this->depthAttr) === 0;
    }

    /**
     * Является ли узел листом (без потомков)
     *
     * @param ActiveRecord $node Узел
     * @return bool
     */
    public function isLeaf(ActiveRecord $node): bool
    {
        return ((int)$node->getAttribute($this->rightAttr) - (int)$node->getAttribute($this->leftAttr)) === 1;
    }

    /**
     * Является ли $node потомком $ancestor
     *
     * @param ActiveRecord $node Проверяемый узел
     * @param ActiveRecord $ancestor Предполагаемый предок
     * @return bool
     */
    public function isDescendantOf(ActiveRecord $node, ActiveRecord $ancestor): bool
    {
        if ($this->treeAttr !== null
            && $node->getAttribute($this->treeAttr) !== $ancestor->getAttribute($this->treeAttr)
        ) {
            return false;
        }

        return $node->getAttribute($this->leftAttr) > $ancestor->getAttribute($this->leftAttr)
            && $node->getAttribute($this->rightAttr) < $ancestor->getAttribute($this->rightAttr);
    }

    // =========================================================================
    // UI-хелперы
    // =========================================================================

    /**
     * Построить плоский список для выпадающего списка (dropdown)
     *
     * Заменяет NestedSetsDropdownTrait и per-module CategoryQuery классы.
     *
     * Порядок корректен для леса деревьев: деревья идут группами (по `sort_order` корня, затем по
     * номеру дерева), внутри дерева — DFS по `lft`. Сортировать по одному `lft` при нескольких корнях
     * нельзя — `lft` у каждого дерева начинается заново, и деревья перемешиваются; `sort_order` осмыслен
     * только у корней, поэтому межтреевый порядок наводится в PHP ({@see orderRowsAsForest}).
     *
     * @param string $nameAttribute Атрибут для отображения ('name', 'title')
     * @param callable|null $filter Callback для фильтрации: fn(ActiveQuery $query): void
     * @param int|null $excludeNodeId ID узла для исключения (вместе с потомками)
     * @param string $indent Символ отступа
     * @param string $keyAttribute Атрибут-ключ результата ('id' по умолчанию; напр. 'slug')
     * @return array<int|string, string> [key => 'отступ + название']
     */
    public function dropdownTree(
        string    $nameAttribute = 'name',
        ?callable $filter = null,
        ?int      $excludeNodeId = null,
        string    $indent = '⚬ ',
        string    $keyAttribute = 'id',
    ): array {
        // Внутри дерева порядок задаёт lft (DFS); межтреевый порядок наводим в PHP.
        $query = ($this->modelClass)::find()->orderBy([$this->leftAttr => SORT_ASC]);

        if ($filter !== null) {
            $filter($query);
        }

        $rows = $query->asArray()->all();

        // Исключаем узел и его потомков
        if ($excludeNodeId !== null) {
            $rows = $this->excludeSubtreeFromRows($rows, $excludeNodeId);
        }

        $rows = $this->orderRowsAsForest($rows);

        $result = [];
        foreach ($rows as $row) {
            $depth = (int)$row[$this->depthAttr];
            $prefix = $depth > 0 ? str_repeat($indent, $depth) . ' ' : '';
            $result[$row[$keyAttribute]] = $prefix . $row[$nameAttribute];
        }

        return $result;
    }

    /**
     * Получить breadcrumbs для узла
     *
     * @param ActiveRecord $node Узел
     * @param string $labelAttribute Атрибут для label
     * @param callable|null $urlCallback Callback для URL: fn(ActiveRecord $node): string
     * @return array [['label' => '...', 'url' => '...'], ...]
     */
    public function breadcrumbs(
        ActiveRecord $node,
        string       $labelAttribute = 'name',
        ?callable    $urlCallback = null,
    ): array {
        $parents = $this->parentsQuery($node)->all();
        $path = array_merge($parents, [$node]);

        $breadcrumbs = [];
        foreach ($path as $item) {
            $crumb = ['label' => $item->{$labelAttribute}];
            if ($urlCallback !== null) {
                $crumb['url'] = $urlCallback($item);
            }
            $breadcrumbs[] = $crumb;
        }

        return $breadcrumbs;
    }

    /**
     * Проверить, можно ли переместить узел в target
     *
     * @param ActiveRecord $node Перемещаемый узел
     * @param ActiveRecord|null $target Целевой узел (null = root)
     * @return bool
     */
    public function canMoveTo(ActiveRecord $node, ?ActiveRecord $target): bool
    {
        if ($target === null) {
            return true;
        }
        if ($node->id === $target->id) {
            return false;
        }
        return !$this->isDescendantOf($target, $node);
    }

    // =========================================================================
    // Утилиты
    // =========================================================================

    /**
     * Построить иерархический массив из плоского
     *
     * @param array $nodes Плоский массив узлов (отсортирован по lft)
     * @param string $idKey Ключ для ID
     * @param string $parentKey Ключ для parentId
     * @param string $childrenKey Ключ для children
     * @return array Иерархический массив
     */
    public static function buildHierarchy(
        array  $nodes,
        string $idKey = 'id',
        string $parentKey = 'parentId',
        string $childrenKey = 'children',
    ): array {
        $tree = [];
        $lookup = [];

        foreach ($nodes as $node) {
            $node[$childrenKey] = [];
            $lookup[$node[$idKey]] = $node;
        }

        foreach ($lookup as $id => $node) {
            if ($node[$parentKey] === null || !isset($lookup[$node[$parentKey]])) {
                $tree[] = &$lookup[$id];
            } else {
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
     * @return array Плоский массив
     */
    public static function flattenHierarchy(array $tree, string $childrenKey = 'children'): array
    {
        $flat = [];

        $flatten = function (array $nodes) use (&$flatten, &$flat, $childrenKey): void {
            foreach ($nodes as $node) {
                $children = $node[$childrenKey] ?? [];
                unset($node[$childrenKey]);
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
     * Валидация целостности дерева
     *
     * @param int|null $treeId ID дерева (для multi-tree)
     * @return array ['isValid' => bool, 'errors' => array]
     */
    public function validateIntegrity(?int $treeId = null): array
    {
        $errors = [];

        $query = ($this->modelClass)::find();
        if ($treeId !== null && $this->treeAttr !== null) {
            $query->andWhere([$this->treeAttr => $treeId]);
        }

        $nodes = $query->orderBy([$this->leftAttr => SORT_ASC])->all();

        if (empty($nodes)) {
            return ['isValid' => true, 'errors' => []];
        }

        // Проверка: нет дублирующихся lft
        $lftValues = array_map(fn($n) => $n->getAttribute($this->leftAttr), $nodes);
        if (count($lftValues) !== count(array_unique($lftValues))) {
            $errors[] = 'Duplicate lft values found';
        }

        // Проверка: нет дублирующихся rgt
        $rgtValues = array_map(fn($n) => $n->getAttribute($this->rightAttr), $nodes);
        if (count($rgtValues) !== count(array_unique($rgtValues))) {
            $errors[] = 'Duplicate rgt values found';
        }

        // Проверка: lft < rgt для каждого узла
        foreach ($nodes as $node) {
            $lft = $node->getAttribute($this->leftAttr);
            $rgt = $node->getAttribute($this->rightAttr);
            if ($lft >= $rgt) {
                $errors[] = "Node {$node->id}: lft >= rgt ({$lft} >= {$rgt})";
            }
        }

        // Проверка: корректность вложенности (rgt - lft + 1 = 2 * count(descendants) + 1)
        foreach ($nodes as $node) {
            $lft = $node->getAttribute($this->leftAttr);
            $rgt = $node->getAttribute($this->rightAttr);

            $descendantCount = ($this->modelClass)::find()
                ->andWhere(['>', $this->leftAttr, $lft])
                ->andWhere(['<', $this->rightAttr, $rgt])
                ->andWhere($this->treeAttr !== null ? [$this->treeAttr => $node->getAttribute($this->treeAttr)] : [])
                ->count();

            $expectedSpan = 2 * $descendantCount + 1;
            $actualSpan = $rgt - $lft + 1;

            if ((int)$expectedSpan !== (int)$actualSpan) {
                $errors[] = "Node {$node->id}: invalid span (expected {$expectedSpan}, got {$actualSpan})";
            }
        }

        return [
            'isValid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Экспорт дерева в JSON
     *
     * @param int|null $treeId ID дерева
     * @param array $attributes Список атрибутов для экспорта (пустой = все)
     * @return string JSON
     */
    public function exportToJson(?int $treeId = null, array $attributes = []): string
    {
        $query = ($this->modelClass)::find()->orderBy([$this->leftAttr => SORT_ASC]);

        if ($treeId !== null && $this->treeAttr !== null) {
            $query->andWhere([$this->treeAttr => $treeId]);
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

    // =========================================================================
    // Приватные хелперы
    // =========================================================================

    /**
     * Добавить условие фильтрации по tree (для multi-tree)
     *
     * @param ActiveQuery $query Запрос
     * @param ActiveRecord $node Узел для получения tree
     */
    private function applyTreeCondition(ActiveQuery $query, ActiveRecord $node): void
    {
        if ($this->treeAttr !== null) {
            $query->andWhere([$this->treeAttr => $node->getAttribute($this->treeAttr)]);
        }
    }

    /**
     * Упорядочить плоский список узлов как лес: деревья идут группами (по `sort_order` корня, затем по
     * номеру дерева), внутри дерева сохраняется входной lft-порядок (DFS).
     *
     * @param array $rows Строки (asArray), уже отсортированные по lft
     * @return array Те же строки в корректном для дерева порядке
     */
    private function orderRowsAsForest(array $rows): array
    {
        if ($this->treeAttr === null || $rows === []) {
            return $rows;
        }

        $groups = [];    // tree => list<row> (входной lft-порядок сохраняется)
        $rootSort = [];  // tree => sort_order корня (для межтреевого порядка)
        foreach ($rows as $row) {
            $tree = $row[$this->treeAttr];
            $groups[$tree][] = $row;
            if ((int)$row[$this->depthAttr] === 0) {
                $rootSort[$tree] = ($this->sortAttr !== null) ? (int)($row[$this->sortAttr] ?? 0) : 0;
            }
        }

        // Порядок деревьев: по sort_order корня, затем по номеру дерева (стабильно и предсказуемо).
        uksort($groups, static function ($a, $b) use ($rootSort): int {
            $sa = $rootSort[$a] ?? PHP_INT_MAX; // группа без видимого корня (напр. отфильтрован) — в конец
            $sb = $rootSort[$b] ?? PHP_INT_MAX;
            return [$sa, (int)$a] <=> [$sb, (int)$b];
        });

        return array_merge(...array_values($groups));
    }

    /**
     * Исключить поддерево узла из массива строк
     *
     * @param array $rows Массив строк (asArray)
     * @param int $excludeNodeId ID исключаемого узла
     * @return array Отфильтрованный массив
     */
    private function excludeSubtreeFromRows(array $rows, int $excludeNodeId): array
    {
        // Находим исключаемый узел
        $excludeNode = null;
        foreach ($rows as $row) {
            if ((int)$row['id'] === $excludeNodeId) {
                $excludeNode = $row;
                break;
            }
        }

        if ($excludeNode === null) {
            return $rows;
        }

        $excludeLft = (int)$excludeNode[$this->leftAttr];
        $excludeRgt = (int)$excludeNode[$this->rightAttr];
        $excludeTree = $this->treeAttr !== null ? $excludeNode[$this->treeAttr] : null;

        return array_values(array_filter($rows, function ($row) use ($excludeLft, $excludeRgt, $excludeTree) {
            $lft = (int)$row[$this->leftAttr];
            $rgt = (int)$row[$this->rightAttr];
            $tree = $this->treeAttr !== null ? $row[$this->treeAttr] : null;

            // Исключаем узлы, попадающие внутрь поддерева
            if ($tree === $excludeTree && $lft >= $excludeLft && $rgt <= $excludeRgt) {
                return false;
            }

            return true;
        }));
    }
}
