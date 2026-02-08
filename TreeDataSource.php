<?php

declare(strict_types=1);

namespace common\treeModule;

use common\treeModule\entities\Node;

/**
 * TreeDataSource - адаптер данных для TreeWidget
 *
 * Преобразует Yii2 ActiveRecord в формат, понятный TypeScript виджету.
 *
 * *Возможности:**
 * - Преобразование AR моделей в TreeNodeDto
 * - Lazy loading children
 * - Кастомный node transformer
 * - Построение иерархии из плоского массива
 * - Сортировка корневых узлов по rootSortAttribute
 *
 * *Использование:**
 * ```php
 * $dataSource = new TreeDataSource(
 *      Menu::class,
 *      fn($model) => ['title' => $model->name],
 *      ['name', 'url'], // SELECT поля
 *      'sort_order'      // сортировка корней
 * );
 * ```
 *
 * @template T of Node
 */
class TreeDataSource
{
    /**
     * @var class-string<T> AR класс модели
     */
    private string $modelClass;

    /**
     * @var callable|null Callback для кастомизации DTO узла
     * Signature: function(ActiveRecord $model): array
     */
    private $nodeTransformer;

    /**
     * @var array Дополнительные поля для выборки из БД
     */
    private array $selectFields = [];

    /**
     * @var string|null Атрибут сортировки корневых узлов
     */
    private ?string $rootSortAttribute;

    /**
     * @var array<int, int|null> Кеш parentId, заполняется при массовой загрузке (fetchTree)
     */
    private array $parentIdCache = [];

    /**
     * @param class-string<T> $modelClass AR класс
     * @param callable|null $nodeTransformer Callback для преобразования модели в DTO
     * @param array $selectFields Дополнительные поля для SELECT
     * @param string|null $rootSortAttribute Атрибут сортировки корней (например, 'sort_order')
     */
    public function __construct(
        string $modelClass,
        ?callable $nodeTransformer = null,
        array $selectFields = [],
        ?string $rootSortAttribute = null
    ) {
        $this->modelClass = $modelClass;
        $this->nodeTransformer = $nodeTransformer;
        $this->selectFields = $selectFields;
        $this->rootSortAttribute = $rootSortAttribute;
    }

    /**
     * Загрузить все дерево
     *
     * @param int|null $treeId ID дерева (для multi-tree)
     * @return array Массив узлов в формате TreeNodeDto
     */
    public function fetchTree(?int $treeId = null): array
    {
        /** @var Node $modelClass */
        $modelClass = $this->modelClass;

        // Сбрасываем кеш перед загрузкой
        $this->parentIdCache = [];

        if ($treeId !== null) {
            // Конкретное дерево — просто ORDER BY lft ASC
            $models = $modelClass::find()
                ->andWhere(['tree' => $treeId])
                ->orderBy(['lft' => SORT_ASC])
                ->all();

            $this->buildParentMap($models);

            return array_map([$this, 'modelToDto'], $models);
        }

        // Все деревья
        if ($this->rootSortAttribute !== null) {
            // Загружаем корни, отсортированные по rootSortAttribute
            $roots = $modelClass::find()
                ->andWhere(['depth' => 0])
                ->orderBy([$this->rootSortAttribute => SORT_ASC])
                ->all();

            // Для каждого корня загружаем потомков и конкатенируем
            $models = [];
            foreach ($roots as $root) {
                $models[] = $root;

                $children = $modelClass::find()
                    ->andWhere(['tree' => $root->tree])
                    ->andWhere(['>', 'lft', 1])
                    ->orderBy(['lft' => SORT_ASC])
                    ->all();

                foreach ($children as $child) {
                    $models[] = $child;
                }
            }
        } else {
            // Без сортировки корней — простой ORDER BY lft
            $models = $modelClass::find()
                ->orderBy(['lft' => SORT_ASC])
                ->all();
        }

        $this->buildParentMap($models);

        return array_map([$this, 'modelToDto'], $models);
    }

    /**
     * Загрузить дочерние узлы (для lazy loading)
     *
     * @param int $parentId ID родительского узла
     * @return array Массив дочерних узлов
     */
    public function loadChildren(int $parentId): array
    {
        /** @var Node $modelClass */
        $modelClass = $this->modelClass;

        $parent = $modelClass::findOne($parentId);
        if (!$parent) {
            return [];
        }

        // Получаем прямых потомков (depth = parent.depth + 1)
        $children = $modelClass::find()
            ->andWhere([
                '>', 'lft', $parent->lft
            ])
            ->andWhere([
                '<', 'rgt', $parent->rgt
            ])
            ->andWhere([
                'depth' => $parent->depth + 1
            ])
            ->andWhere([
                'tree' => $parent->tree
            ])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        // Кешируем parentId для загруженных дочерних
        foreach ($children as $child) {
            $this->parentIdCache[$child->id] = $parentId;
        }

        return array_map([$this, 'modelToDto'], $children);
    }

    /**
     * Получить один узел по ID
     *
     * @param int $nodeId
     * @return array|null
     */
    public function getNode(int $nodeId): ?array
    {
        /** @var Node $modelClass */
        $modelClass = $this->modelClass;

        $model = $modelClass::findOne($nodeId);
        if (!$model) {
            return null;
        }

        return $this->modelToDto($model);
    }

    /**
     * Преобразовать модель в DTO для TypeScript виджета
     *
     * @param Node $model
     * @return array TreeNodeDto
     */
    public function modelToDto(Node $model): array
    {
        // Базовая структура
        $dto = [
            'id' => $model->id,
            'parentId' => $model->depth > 0 ? $this->findParentId($model) : null,
            'rootId' => $this->findRootId($model),
            'lft' => $model->lft,
            'rgt' => $model->rgt,
            'depth' => $model->depth,
            'status' => $this->normalizeStatus($model->status ?? 0),
            'hasChildren' => ($model->rgt - $model->lft) > 1,
        ];

        // Добавляем sort_order для корневых узлов
        if ($this->rootSortAttribute !== null
            && (int)$model->depth === 0
            && $model->hasAttribute($this->rootSortAttribute)
        ) {
            $dto['order'] = (int)$model->getAttribute($this->rootSortAttribute);
        }

        // Если есть кастомный трансформер, применяем его
        if ($this->nodeTransformer !== null) {
            $customData = call_user_func($this->nodeTransformer, $model);
            $dto = array_merge($dto, $customData);
        } else {
            // Иначе добавляем все атрибуты модели
            foreach ($model->attributes as $key => $value) {
                if (!isset($dto[$key])) {
                    $dto[$key] = $value;
                }
            }
        }

        return $dto;
    }

    /**
     * Построить карту parentId из отсортированного по lft массива за O(n)
     *
     * Использует стек для отслеживания текущей цепочки предков.
     *
     * @param Node[] $models Массив моделей, отсортированный по lft внутри каждого дерева
     */
    private function buildParentMap(array $models): void
    {
        // Стек: [(id, rgt), ...] — текущая цепочка предков
        $stack = [];

        foreach ($models as $model) {
            $id = $model->id;
            $lft = (int)$model->lft;
            $rgt = (int)$model->rgt;
            $depth = (int)$model->depth;

            // Убираем из стека узлы, которые уже не являются предками текущего
            while (!empty($stack)) {
                $top = end($stack);
                if ($top['rgt'] < $lft || $top['tree'] !== $model->tree) {
                    array_pop($stack);
                } else {
                    break;
                }
            }

            if ($depth === 0) {
                // Корневой узел
                $this->parentIdCache[$id] = null;
            } elseif (!empty($stack)) {
                // Родитель — последний элемент стека
                $top = end($stack);
                $this->parentIdCache[$id] = $top['id'];
            }

            $stack[] = ['id' => $id, 'rgt' => $rgt, 'tree' => $model->tree];
        }
    }

    /**
     * Найти ID родителя (если есть)
     *
     * @param Node $model
     * @return int|null
     */
    private function findParentId(Node $model): ?int
    {
        if ((int)$model->depth === 0) {
            return null;
        }

        // Проверяем кеш
        if (array_key_exists($model->id, $this->parentIdCache)) {
            return $this->parentIdCache[$model->id];
        }

        // Fallback: прямой запрос
        $modelClass = $this->modelClass;
        $parent = $modelClass::find()
            ->andWhere(['<', 'lft', $model->lft])
            ->andWhere(['>', 'rgt', $model->rgt])
            ->andWhere(['depth' => $model->depth - 1])
            ->andWhere(['tree' => $model->tree])
            ->one();

        $parentId = $parent ? $parent->id : null;
        $this->parentIdCache[$model->id] = $parentId;

        return $parentId;
    }

    /**
     * Найти ID корневого узла
     *
     * @param Node $model
     * @return int
     */
    private function findRootId(Node $model): int
    {
        // Поле 'tree' содержит ID корня
        // Для корневых узлов tree === id
        return $model->tree ?? $model->id;
    }

    /**
     * Нормализовать статус в формат виджета
     *
     * @param int|string $status
     * @return string
     */
    private function normalizeStatus(int|string $status): string
    {
        // Преобразуем различные значения в 'active'/'inactive'
        if (is_numeric($status)) {
            return (int)$status === 1 ? 'active' : 'inactive';
        }

        if (is_string($status)) {
            $status = strtolower($status);
            if (in_array($status, ['1', 'active', 'enabled', 'yes'])) {
                return 'active';
            }
            if (in_array($status, ['0', 'inactive', 'disabled', 'no'])) {
                return 'inactive';
            }
        }

        return (string)$status;
    }

    /**
     * Создать билдер дерева для hierarchical формата
     *
     * @param array $nodes Плоский массив узлов
     * @return array Иерархический массив
     */
    public static function buildHierarchy(array $nodes): array
    {
        $tree = [];
        $lookup = [];

        // Индексируем узлы по ID
        foreach ($nodes as $node) {
            $node['children'] = [];
            $lookup[$node['id']] = $node;
        }

        // Строим дерево
        foreach ($lookup as $id => $node) {
            if ($node['parentId'] === null) {
                $tree[] = &$lookup[$id];
            } else {
                if (isset($lookup[$node['parentId']])) {
                    $lookup[$node['parentId']]['children'][] = &$lookup[$id];
                }
            }
        }

        return $tree;
    }
}
