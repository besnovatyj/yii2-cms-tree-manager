# Nested Sets Manager — Управление деревьями Nested Sets для Yii2

Пакет предоставляет универсальный набор классов для интеграции управления Nested Sets деревьями в любой Yii2 модуль:
фасад CRUD-операций, generic контроллер, TypeScript виджет и адаптер данных.

## Возможности

- Готовый Yii2 виджет (TypeScript) для управления деревом
- Generic контроллер с полным набором CRUD actions
- Фасад `TreeManager` для работы с деревом через DI-контейнер
- Адаптер данных `TreeDataSource` для связи AR моделей с виджетом
- Утилиты чтения `TreeQueryScope` (dropdownTree, breadcrumbs, descendants и т.д.)
- Поддержка lazy loading, multi-tree, серверных форм
- Drag & Drop (desktop + mobile long-press)
- Сортировка корневых узлов
- Проверка целостности дерева

---

## Архитектура

```
Модуль (Gallery, Menu, ...)
    │
    ├─ config/container.php          → регистрирует TreeManager в DI
    ├─ entities/Category.php         → extends Node
    ├─ forms/backend/CategoryForm.php → implements TreeNodeFormInterface
    ├─ controllers/backend/          → extends TreeController
    └─ views/backend/category/       → TreeWidget::widget([...])

Пакет besnovatyj/yii2-nested-sets (отдельный composer-пакет)
    │
    └─ NestedSetsService, NestedSetsRepository, NestedSetsColumnMap, NestedSetsException

Пакет @besnovatyj/tree-widget-core (npm)
    │
    └─ TS-виджет дерева (ITreeDataSource + HTTP-реализация); фасад бандлит его в assets/dist/

Пакет tree-manager (этот)
    │
    └─ nested-sets-manager/
        ├─ TreeManager.php           → Фасад CRUD (конфигурируется через DI)
        ├─ TreeController.php        → Generic контроллер с actions
        ├─ TreeDataSource.php        → AR → DTO адаптер для виджета
        ├─ TreeQueryScope.php        → Read-утилиты (dropdown, breadcrumbs, ...)
        ├─ TreeWidget.php            → Yii2 виджет
        ├─ entities/Node.php         → Базовый AR класс узла
        ├─ forms/TreeNodeFormInterface.php
        └─ services/TreeServiceInterface.php
```

---

## Пошаговая интеграция

Ниже — реальный пример из модуля Gallery.

### Шаг 1. Entity — наследовать Node

Модель дерева наследует `Node` и определяет фабричные методы `create()` / `edit()`:

```php
<?php

namespace Besnovatyj\Gallery\entities;

use Besnovatyj\TreeManager\Manager\entities\Node;

/**
 * @property int $id
 * @property int $lft
 * @property int $rgt
 * @property int $depth
 * @property int $tree
 * @property string $name
 * @property string $slug
 * @property string $description
 * @property int $status
 * @property int $sort_order
 */
class Category extends Node
{
    public static function create($name, $slug, $description, ...): self
    {
        $category = new static();
        $category->name = $name;
        $category->slug = $slug;
        $category->description = $description;
        // ...
        return $category;
    }

    public function edit($name, $slug, $description, ...): void
    {
        $this->name = $name;
        $this->slug = $slug;
        $this->description = $description;
        // ...
    }

    public static function tableName(): string
    {
        return '{{%gallery_categories}}';
    }

    public function transactions(): array
    {
        return [self::SCENARIO_DEFAULT => self::OP_ALL];
    }
}
```

### Шаг 2. Миграция — структура таблицы

Обязательные колонки для Nested Sets:

```php
$this->createTable('{{%gallery_categories}}', [
    'id' => $this->primaryKey(),
    'tree' => $this->integer(10)->null(),
    'lft' => $this->integer(10)->notNull(),
    'rgt' => $this->integer(10)->notNull(),
    'depth' => $this->integer(10)->notNull(),
    'status' => $this->smallInteger(1)->defaultValue(0),
    'sort_order' => $this->integer(10)->defaultValue(0),
    // ... ваши поля
]);

// Индексы для производительности
$this->createIndex('idx-depth', '{{%gallery_categories}}', 'depth');
$this->createIndex('idx-tree-rgt', '{{%gallery_categories}}', ['tree', 'rgt']);
$this->createIndex('idx-tree-lft-rgt', '{{%gallery_categories}}', ['tree', 'lft', 'rgt']);
```

### Шаг 3. Форма — реализовать TreeNodeFormInterface

Форма должна реализовать `TreeNodeFormInterface` с обязательными свойствами `nodeId`, `parentId`, `status`:

```php
<?php

namespace Besnovatyj\Gallery\forms\backend;

use Besnovatyj\TreeManager\Manager\forms\TreeNodeFormInterface;

class CategoryForm extends CompositeForm implements TreeNodeFormInterface
{
    public int|string|null $nodeId = null {
        get { return $this->nodeId; }
    }
    public int|string|null $parentId = null {
        get { return $this->parentId; }
    }
    public int|string $status = 0 {
        get { return $this->status; }
    }

    public string $name = '';
    public string $slug = '';
    public string $description = '';

    private ?Category $_category = null;

    public function __construct(?Category $category = null, ?int $parentId = null, $config = [])
    {
        $this->parentId = $parentId;
        if ($category) {
            $this->nodeId = $category->id;
            $this->name = $category->name;
            $this->slug = $category->slug;
            $this->description = $category->description;
            $this->_category = $category;
        }
        parent::__construct($config);
    }

    // formName() должен возвращать '' для корректной работы с TreeController
    public function formName(): string
    {
        return '';
    }

    // ...rules, attributeLabels и т.д.
}
```

### Шаг 4. DI-контейнер — зарегистрировать TreeManager

В `config/container.php` модуля:

```php
<?php

use Besnovatyj\Gallery\entities\Category;
use Besnovatyj\TreeManager\Manager\entities\Node;
use Besnovatyj\TreeManager\Manager\forms\TreeNodeFormInterface;
use Besnovatyj\TreeManager\Manager\TreeManager;
use Besnovatyj\TreeManager\Manager\TreeQueryScope;

return function (\yii\di\Container $container): void {
    // TreeManager — главный сервис управления деревом
    $container->setSingleton('gallery.tree.manager', function () use ($container) {
        $galleriesRepo = new GalleryRepository();
        return new TreeManager(
            modelClass: Category::class,

            // Фабрика создания нового узла
            entityFactory: function (TreeNodeFormInterface $form): Category {
                return Category::create(
                    $form->name,
                    $form->slug,
                    $form->description,
                    // ...
                );
            },

            // Обновление существующего узла
            entityUpdater: function (Node $node, TreeNodeFormInterface $form): Node {
                /** @var Category $node */
                $node->edit(
                    $form->name,
                    $form->slug,
                    $form->description,
                    // ...
                );
                return $node;
            },

            // Опционально: проверка перед удалением
            deleteGuard: function (Node $node) use ($galleriesRepo): void {
                /** @var Category $node */
                if ($galleriesRepo->existsByMainCategory($node->id)) {
                    throw new DomainException('Нельзя удалить категорию с привязанными элементами.');
                }
            },
        );
    });

    // Опционально: TreeQueryScope для read-операций
    $container->setSingleton('gallery.tree.scope', function () {
        return new TreeQueryScope(Category::class);
    });
};
```

### Шаг 5. Контроллер — наследовать TreeController

```php
<?php

namespace Besnovatyj\Gallery\controllers\backend;

use Besnovatyj\Gallery\entities\Category;
use Besnovatyj\Gallery\forms\backend\CategoryForm;
use Besnovatyj\TreeManager\Manager\controllers\TreeController;
use Besnovatyj\TreeManager\Manager\TreeDataSource;
use Yii;

class CategoryController extends TreeController
{
    public function __construct($id, $module, $config = [])
    {
        $this->treeManager = Yii::$container->get('gallery.tree.manager');

        $this->dataSource = new TreeDataSource(
            Category::class,
            function (Category $model) {
                return [
                    'id' => $model->id,
                    'title' => $model->name,
                    'slug' => $model->slug,
                ];
            },
            'sort_order' // Атрибут сортировки корней
        );

        $this->createFormClass = CategoryForm::class;
        $this->updateFormClass = CategoryForm::class;
        $this->formView = '_form';
        $this->indexTitle = 'Управление категориями';

        parent::__construct($id, $module, $config);
    }
}
```

**Альтернативный вариант** — без наследования, через `controllerMap` в `Module.php`:

```php
use Besnovatyj\TreeManager\Manager\controllers\TreeController;
use yii\di\Instance;

$this->controllerMap['category'] = [
    'class' => TreeController::class,
    'treeManager' => Instance::of('gallery.tree.manager'),
    'dataSource' => new TreeDataSource(Category::class, ...),
    'createFormClass' => CategoryForm::class,
    'updateFormClass' => CategoryForm::class,
    'formView' => '@Besnovatyj/Gallery/views/backend/category/_form',
    'indexTitle' => 'Управление категориями',
];
```

### Шаг 6. View — TreeWidget

`views/backend/category/index.php`:

```php
<?php

use Besnovatyj\Gallery\forms\backend\CategoryForm;
use Besnovatyj\TreeManager\Manager\TreeDataSource;
use Besnovatyj\TreeManager\Manager\TreeWidget;
use yii\helpers\Url;

/** @var TreeDataSource $treeDataSource */

?>

<?= TreeWidget::widget([
    'dataSource' => $treeDataSource,

    'endpoints' => [
        'loadChildren' => Url::to(['/Gallery/backend/category/load-children']),
        'createNode' => Url::to(['/Gallery/backend/category/create']),
        'updateNode' => Url::to(['/Gallery/backend/category/update']),
        'deleteNode' => Url::to(['/Gallery/backend/category/delete']),
        'moveNode' => Url::to(['/Gallery/backend/category/move']),
        'toggleStatus' => Url::to(['/Gallery/backend/category/toggle-status']),
        'checkIntegrity' => Url::to(['/Gallery/backend/category/check-integrity']),
    ],

    'serverForms' => [
        'enabled' => true,
        'display' => 'modal',
        'errorStrategy' => 'both',
        'operations' => [
            'create' => true,
            'edit' => true,
        ],
        'getFormUrl' => Url::to(['/Gallery/backend/category/get-form']),
    ],

    'permissions' => [
        'canCreate' => true,
        'canUpdate' => true,
        'canDelete' => true,
        'canMove' => true,
    ],

    'titleField' => 'title',
    'enablePersistence' => true,
    'storageKey' => 'Gallery-category-tree-state',
]) ?>
```

### Шаг 7. View формы — _form.php

Форма рендерится серверными формами (server forms) в модальном окне. Обязательны скрытые поля `nodeId` и `parentId`:

```php
<?php $form = ActiveForm::begin(); ?>
<?= $form->errorSummary($model) ?>

<?php if ($model->parentId !== null) {
    echo $form->field($model, 'parentId')->hiddenInput()->label(false);
} ?>
<?= $form->field($model, 'nodeId')->hiddenInput()->label(false) ?>

<?= $form->field($model, 'name')->textInput(['maxlength' => true]) ?>
<?= $form->field($model, 'slug')->textInput(['maxlength' => true]) ?>
<?= $form->field($model, 'description')->textarea(['rows' => 2]) ?>
<?= $form->field($model, 'status')->dropDownList([true => 'Вкл.', false => 'Выкл.']) ?>

<?php ActiveForm::end(); ?>
```

---

## API Reference

### TreeManager

Фасад для всех CRUD-операций над деревом. Конфигурируется через конструктор и регистрируется в DI-контейнере.

**Конструктор:**

```php
new TreeManager(
    string $modelClass,               // AR класс (наследник Node)
    Closure $entityFactory,            // fn(TreeNodeFormInterface): Node — создание
    Closure $entityUpdater,            // fn(Node, TreeNodeFormInterface): Node — обновление
    ?NestedSetsColumnMap $columnMap,   // Маппинг колонок (по умолчанию стандартный)
    ?Closure $deleteGuard,             // fn(Node): void — проверка перед удалением
)
```

**Методы:**

| Метод | Описание |
|-------|---------|
| `createNode(TreeNodeFormInterface $form): Node` | Создать узел |
| `updateNode(TreeNodeFormInterface $form): Node` | Обновить узел |
| `deleteNode(int $nodeId, string $mode = 'subtree'): void` | Удалить узел (mode: `subtree` или `reparent`) |
| `moveNode(int $nodeId, ?int $targetParentId, string $position, ?int $referenceId = null): Node` | Переместить узел (position: `inside`, `before`, `after`) |
| `toggleStatus(int $nodeId): Node` | Переключить статус |
| `getNode(int $nodeId): Node` | Получить узел по ID |
| `moveRootBefore(int $rootId, int $targetRootId): void` | Переместить корень перед другим |
| `moveRootAfter(int $rootId, int $targetRootId): void` | Переместить корень после другого |
| `reindexRoots(): void` | Перенумеровать sort_order корней |
| `canMoveHere(int $nodeId, int $targetId): bool` | Проверка возможности перемещения |

### TreeController

Generic контроллер. Все зависимости — через public-свойства.

**Свойства (задаются в конструкторе или через controllerMap):**

| Свойство | Тип | Описание |
|----------|-----|---------|
| `$treeManager` | `TreeManager` | Менеджер дерева |
| `$dataSource` | `TreeDataSource` | Источник данных для виджета |
| `$createFormClass` | `string` | Класс формы создания |
| `$updateFormClass` | `string` | Класс формы редактирования |
| `$formView` | `string` | Путь к view-файлу формы |
| `$indexTitle` | `string` | Заголовок страницы index |

**Actions:**

| Action | HTTP | Описание |
|--------|------|---------|
| `actionIndex()` | GET | Страница с виджетом |
| `actionCreate()` | POST | Создать узел (JSON) |
| `actionUpdate(int $id)` | POST | Обновить узел (JSON) |
| `actionDelete(int $id)` | POST | Удалить узел (JSON) |
| `actionMove()` | POST | Переместить узел (JSON) |
| `actionToggleStatus(int $id)` | POST | Переключить статус (JSON) |
| `actionLoadChildren(int $id)` | GET | Lazy loading потомков (JSON) |
| `actionGetForm()` | GET | Получить HTML формы (JSON) |
| `actionCheckIntegrity()` | GET | Проверка целостности дерева (JSON) |

### TreeDataSource

Адаптер: преобразует AR модели в TreeNodeDto для TypeScript виджета.

**Конструктор:**

```php
new TreeDataSource(
    string $modelClass,                // AR класс (наследник Node)
    ?callable $nodeTransformer = null, // fn(Node): array — кастомизация DTO
    ?string $rootSortAttribute = null  // Атрибут сортировки корней (например, 'sort_order')
)
```

**Методы:**

| Метод | Описание |
|-------|---------|
| `fetchTree(?int $treeId = null): array` | Загрузить всё дерево (или конкретное по treeId) |
| `loadChildren(int $parentId): array` | Lazy loading дочерних узлов |
| `getNode(int $nodeId): ?array` | Получить один узел как DTO |
| `modelToDto(Node $model): array` | Преобразовать модель в DTO |

### TreeQueryScope

Утилиты для read-запросов к дереву (без модификации данных).

**Конструктор:**

```php
new TreeQueryScope(string $modelClass)
```

**Query builders** (возвращают `ActiveQuery` для чейнирования):

| Метод | Описание |
|-------|---------|
| `descendantsQuery(ActiveRecord $node, bool $andSelf = false)` | Все потомки узла |
| `childrenQuery(ActiveRecord $node)` | Прямые потомки (1 уровень) |
| `parentsQuery(ActiveRecord $node, bool $andSelf = false)` | Предки узла |
| `rootsQuery()` | Корневые узлы |
| `leavesQuery(ActiveRecord $node)` | Листовые узлы |

**Shortcuts:**

| Метод | Описание |
|-------|---------|
| `descendantIds(ActiveRecord $node, bool $andSelf = false): array` | ID всех потомков |
| `childIds(ActiveRecord $node): array` | ID прямых потомков |

**Предикаты:**

| Метод | Описание |
|-------|---------|
| `isRoot(ActiveRecord $node): bool` | Является ли корнем |
| `isLeaf(ActiveRecord $node): bool` | Является ли листом |
| `isDescendantOf(ActiveRecord $node, ActiveRecord $ancestor): bool` | Является ли потомком |

**UI-хелперы:**

| Метод | Описание |
|-------|---------|
| `dropdownTree(string $nameAttribute = 'name', ?callable $filter = null, ?int $excludeNodeId = null, string $indent = '⚬ '): array` | Dropdown-список для `<select>` |
| `breadcrumbs(ActiveRecord $node, string $labelAttribute = 'name', ?callable $urlCallback = null): array` | Breadcrumbs до узла |
| `canMoveTo(ActiveRecord $node, ?ActiveRecord $target): bool` | Проверка перемещения |

**Утилиты:**

| Метод | Описание |
|-------|---------|
| `validateIntegrity(?int $treeId = null): array` | Проверка целостности дерева |
| `exportToJson(?int $treeId = null, array $attributes = []): string` | Экспорт в JSON |
| `buildHierarchy(array $nodes, ...): array` | Построить иерархию из плоского массива |

### TreeWidget

Yii2 виджет для рендеринга TypeScript виджета дерева.

**Обязательные параметры:**

| Свойство | Тип | Описание |
|----------|-----|---------|
| `dataSource` | `TreeDataSource` | Источник данных |
| `endpoints` | `array` | URL для CRUD операций (обязательны: `createNode`, `updateNode`, `deleteNode`, `moveNode`) |

**Опциональные параметры:**

| Свойство | Тип | По умолчанию | Описание |
|----------|-----|-------------|---------|
| `permissions` | `array` | Все `true` | Права: `canCreate`, `canUpdate`, `canDelete`, `canMove`, `canToggleStatus` |
| `titleField` | `string` | `'name'` | Поле для заголовка узла |
| `treeId` | `?int` | `null` | ID конкретного дерева (multi-tree) |
| `enablePersistence` | `bool` | `true` | Сохранение состояния в storage |
| `storageKey` | `string` | `'tree-widget-state'` | Ключ storage |
| `storageType` | `string` | `'localStorage'` | Тип: `localStorage`, `sessionStorage`, `memory` |
| `containerOptions` | `array` | `[]` | HTML-атрибуты контейнера |
| `serverForms` | `?array` | `null` | Конфигурация серверных форм |
| `ui` | `array` | `[]` | UI-настройки (locale, texts, confirmDelete, deleteModes) |
| `performance` | `array` | `[]` | Настройки (debounceMs, throttleMs) |
| `jsOptions` | `array` | `[]` | Дополнительные опции для JS |

**Конфигурация `serverForms`:**

```php
'serverForms' => [
    'enabled' => true,
    'display' => 'modal',          // 'modal' или 'bottomSheet'
    'errorStrategy' => 'both',     // 'fieldErrors', 'htmlReplace', 'both'
    'operations' => [
        'create' => true,
        'edit' => true,
    ],
    'getFormUrl' => Url::to(['/module/controller/get-form']),
],
```

### TreeNodeFormInterface

Контракт для форм узла:

```php
interface TreeNodeFormInterface
{
    public int|string|null $nodeId { get; }
    public int|string|null $parentId { get; }
    public int|string $status { get; }
}
```

### Node

Базовый AR класс для сущностей дерева. Определяет свойства: `id`, `tree`, `lft`, `rgt`, `depth`, `status`, `slug`, `sort_order`.

---

## Кастомизация стилей

Виджет использует CSS-переменные:

```css
:root {
    --ns-tree-primary: #0d6efd;
    --ns-tree-bg: #ffffff;
    --ns-tree-border: #dee2e6;
    --ns-tree-text: #212529;
    --ns-tree-spacing-sm: 0.25rem;
    --ns-tree-spacing-md: 0.5rem;
    --ns-tree-spacing-lg: 1rem;
    --ns-tree-border-radius: 0.25rem;
    --ns-tree-transition: all 0.2s ease;
}
```

---

## Troubleshooting

### Виджет не рендерится

- Собран ли TypeScript виджет (dist/index.js и dist/styles.css)
- Зарегистрирован ли `TreeAsset`
- Есть ли данные в `dataSource->fetchTree()`

### CRUD операции не работают

- URL endpoints корректны
- CSRF токен передаётся (TreeWidget передаёт его автоматически)
- TreeManager зарегистрирован в DI-контейнере
- Форма реализует `TreeNodeFormInterface`
- `formName()` формы возвращает `''`

### Drag & Drop не работает на мобильных

- CSS для `.ns-tree-node-drag-handle` загружен
- Нет конфликтов с другими touch handlers
- `permissions.canMove` = `true`

---

**Версия:** 1.0.0
**Дата обновления:** 2026-04-29
