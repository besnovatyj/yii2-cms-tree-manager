# TODO - неактуально, обновить


# TreeModule - Универсальная интеграция Nested Sets для Yii2

Модуль предоставляет готовую кодовую базу для быстрой интеграции Tree Widget (TypeScript) в любой Yii2 модуль, использующий Nested Sets.

## 🎯 Возможности

- ✅ Готовый Yii2 виджет для рендеринга дерева
- ✅ Типовые CRUD action'ы через trait
- ✅ Сервисный слой для работы с деревом
- ✅ Адаптер данных для связи AR моделей с TS виджетом
- ✅ Поддержка lazy loading
- ✅ Поддержка multi-tree (несколько деревьев в одной таблице)
- ✅ Полная типизация и совместимость с TypeScript виджетом
- ✅ Минимальный boilerplate код

---

## 📦 Установка

### 1. Убедитесь что TypeScript виджет собран

```bash
cd /workspace/app/common/treeWidget
npm install
npm run build
```

### 2. Подготовьте Entity модель

Ваша модель должна использовать `paulzi/yii2-nested-sets`:

```php
<?php

namespace modules\yourmodule\entities;

use paulzi\nestedsets\NestedSetsBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property int $tree
 * @property int $lft
 * @property int $rgt
 * @property int $depth
 * @property int $status
 * @property string $name
 *
 * @mixin NestedSetsBehavior
 */
class YourEntity extends ActiveRecord
{
    public function behaviors(): array
    {
        return [
            [
                'class' => NestedSetsBehavior::class,
                'treeAttribute' => 'tree',
            ],
        ];
    }

    public function transactions(): array
    {
        return [
            self::SCENARIO_DEFAULT => self::OP_ALL,
        ];
    }

    public static function tableName(): string
    {
        return '{{%yourmodule_entities}}';
    }
}
```

### 3. Создайте Controller с TreeControllerTrait

```php
<?php

namespace modules\yourmodule\controllers\backend;

use common\components\controller\BaseController;
use common\treeModule\controllers\TreeControllerTrait;
use common\treeModule\TreeDataSource;
use modules\yourmodule\entities\YourEntity;
use yii\db\ActiveRecord;
use yii\helpers\Url;

class TreeController extends BaseController
{
    use TreeControllerTrait;

    /**
     * Указываем класс AR модели
     */
    protected function getTreeModelClass(): string
    {
        return YourEntity::class;
    }

    /**
     * Создаём TreeDataSource с кастомным transformer
     */
    protected function getTreeDataSource(): TreeDataSource
    {
        return new TreeDataSource(
            YourEntity::class,
            function (YourEntity $model) {
                return [
                    'title' => $model->name,
                    // Добавьте любые дополнительные поля
                    'customField' => $model->someField,
                ];
            },
            ['name', 'someField'] // Дополнительные поля для SELECT
        );
    }

    /**
     * Создание узла из данных POST
     */
    protected function createNodeFromRequest(array $data): ActiveRecord
    {
        $entity = new YourEntity();
        $entity->name = $data['name'] ?? '';
        $entity->status = $data['status'] ?? 1;
        return $entity;
    }

    /**
     * Обновление узла из данных POST
     */
    protected function updateNodeFromRequest(ActiveRecord $node, array $data): void
    {
        /** @var YourEntity $node */
        $node->name = $data['name'] ?? $node->name;
        $node->status = $data['status'] ?? $node->status;
    }

    /**
     * Action для отображения страницы с деревом
     */
    public function actionIndex(): string
    {
        return $this->render('index');
    }
}
```

### 4. Создайте View с виджетом

`modules/yourmodule/views/backend/tree/index.php`:

```php
<?php

use common\treeModule\TreeWidget;
use common\treeModule\TreeDataSource;
use modules\yourmodule\entities\YourEntity;
use yii\helpers\Url;

/** @var yii\web\View $this */

$this->title = 'Управление деревом';

?>

<div class="tree-page">
    <h1><?= $this->title ?></h1>

    <?= TreeWidget::widget([
        'dataSource' => new TreeDataSource(
            YourEntity::class,
            function (YourEntity $model) {
                return [
                    'title' => $model->name,
                ];
            }
        ),
        'endpoints' => [
            'loadChildren' => Url::to(['/yourmodule/tree/load-children']),
            'createNode' => Url::to(['/yourmodule/tree/create']),
            'updateNode' => Url::to(['/yourmodule/tree/update']),
            'deleteNode' => Url::to(['/yourmodule/tree/delete']),
            'moveNode' => Url::to(['/yourmodule/tree/move']),
            'toggleStatus' => Url::to(['/yourmodule/tree/toggle-status']),
        ],
        'permissions' => [
            'canCreate' => Yii::$app->user->can('yourmodule.create'),
            'canUpdate' => Yii::$app->user->can('yourmodule.update'),
            'canDelete' => Yii::$app->user->can('yourmodule.delete'),
            'canMove' => Yii::$app->user->can('yourmodule.move'),
        ],
        'titleField' => 'title',
        'enablePersistence' => true,
        'storageKey' => 'yourmodule-tree-state',
    ]) ?>
</div>
```

### 5. (Опционально) Используйте TreeServiceTrait в сервисах

```php
<?php

namespace modules\yourmodule\services;

use common\treeModule\services\TreeServiceTrait;
use modules\yourmodule\entities\YourEntity;
use modules\yourmodule\repositories\YourRepository;

class YourService
{
    use TreeServiceTrait;

    private YourRepository $repository;

    public function __construct(YourRepository $repository)
    {
        $this->repository = $repository;
    }

    protected function getTreeModelClass(): string
    {
        return YourEntity::class;
    }

    /**
     * Создать новый элемент
     */
    public function create(string $name, ?int $parentId = null): YourEntity
    {
        $entity = new YourEntity();
        $entity->name = $name;
        $entity->status = 1;

        // Используем метод из trait
        $this->saveAsTreeNode($entity, $parentId);

        return $entity;
    }

    /**
     * Переместить элемент
     */
    public function move(int $nodeId, ?int $targetParentId): bool
    {
        // Используем метод из trait
        return $this->moveNode($nodeId, $targetParentId, 'inside');
    }

    /**
     * Получить breadcrumbs до узла
     */
    public function getBreadcrumbs(int $nodeId): array
    {
        // Используем метод из trait
        return $this->getPath($nodeId);
    }
}
```

---

## 🔧 API Reference

### TreeWidget

**Обязательные параметры:**

- `dataSource` - экземпляр `TreeDataSource`
- `endpoints` - массив URL для CRUD операций

**Опциональные параметры:**

- `permissions` - права доступа (по умолчанию все `true`)
- `titleField` - поле для отображения заголовка (по умолчанию `'name'`)
- `treeId` - ID конкретного дерева для multi-tree
- `enablePersistence` - сохранение состояния в localStorage (по умолчанию `true`)
- `storageKey` - ключ для localStorage
- `containerOptions` - HTML атрибуты контейнера
- `jsOptions` - дополнительные опции для JS виджета

### TreeDataSource

**Конструктор:**

```php
new TreeDataSource(
    string $modelClass,           // AR класс с NestedSetsBehavior
    ?callable $nodeTransformer,   // Callback для преобразования модели
    array $selectFields = []      // Дополнительные поля для SELECT
)
```

**Методы:**

- `fetchTree(?int $treeId): array` - загрузить всё дерево
- `loadChildren($parentId): array` - загрузить детей (lazy)
- `getNode($nodeId): ?array` - получить один узел
- `modelToDto(ActiveRecord $model): array` - преобразовать в DTO
- `static buildHierarchy(array $nodes): array` - построить иерархию

### TreeControllerTrait

**Абстрактные методы (нужно реализовать):**

- `getTreeModelClass(): string`
- `getTreeDataSource(): TreeDataSource`
- `createNodeFromRequest(array $data): ActiveRecord`
- `updateNodeFromRequest(ActiveRecord $node, array $data): void`

**Доступные action'ы:**

- `actionLoadChildren($id)` - GET/POST `/load-children?id=123`
- `actionCreate()` - POST `/create`
- `actionUpdate($id)` - POST `/update?id=123`
- `actionDelete($id)` - POST `/delete?id=123`
- `actionMove()` - POST `/move`
- `actionToggleStatus($id)` - POST `/toggle-status?id=123`
- `actionCheckIntegrity()` - GET/POST `/check-integrity`

### TreeServiceTrait

**Абстрактные методы:**

- `getTreeModelClass(): string`

**Доступные методы:**

- `saveAsTreeNode($node, $parentId): bool` - сохранить узел в дерево
- `moveNode($nodeId, $targetParentId, $position, $referenceId): bool`
- `deleteNode($nodeId): bool`
- `getDescendants($nodeId, $depth): array`
- `getChildren($nodeId): array`
- `getRoots(): array`
- `getPath($nodeId): array` - breadcrumbs
- `isDescendantOf($nodeId, $ancestorId): bool`
- `moveUp($nodeId): bool`
- `moveDown($nodeId): bool`
- `getNodeDepth($nodeId): int`
- `isRoot($nodeId): bool`
- `hasChildren($nodeId): bool`

---

## 📋 Примеры использования

### Multi-Tree (несколько деревьев в одной таблице)

```php
// В контроллере
public function actionIndex(int $treeId = 1): string
{
    return $this->render('index', ['treeId' => $treeId]);
}

// В view
<?= TreeWidget::widget([
    'dataSource' => new TreeDataSource(Menu::class),
    'treeId' => $treeId, // Указываем конкретное дерево
    'endpoints' => [...],
]) ?>
```

### Кастомная трансформация данных

```php
$dataSource = new TreeDataSource(
    Product::class,
    function (Product $model) {
        return [
            'title' => $model->name,
            'price' => $model->price,
            'inStock' => $model->stock > 0,
            'image' => $model->getImageUrl(),
        ];
    },
    ['name', 'price', 'stock'] // SELECT только нужные поля
);
```

### Проверка прав доступа

```php
<?= TreeWidget::widget([
    'dataSource' => $dataSource,
    'permissions' => [
        'canCreate' => Yii::$app->user->can('menu.create'),
        'canUpdate' => Yii::$app->user->can('menu.update'),
        'canDelete' => Yii::$app->user->can('menu.delete'),
        'canMove' => Yii::$app->user->can('menu.move'),
    ],
    'endpoints' => [...],
]) ?>
```

### Работа с сервисами

```php
class MenuService
{
    use TreeServiceTrait;

    protected function getTreeModelClass(): string
    {
        return Menu::class;
    }

    public function createRootMenu(string $name): Menu
    {
        $menu = new Menu();
        $menu->name = $name;
        $this->saveAsTreeNode($menu, null); // null = root
        return $menu;
    }

    public function createSubMenu(string $name, int $parentId): Menu
    {
        $menu = new Menu();
        $menu->name = $name;
        $this->saveAsTreeNode($menu, $parentId);
        return $menu;
    }

    public function getMenuBreadcrumbs(int $menuId): array
    {
        return $this->getPath($menuId);
    }

    public function canMoveHere(int $nodeId, int $targetId): bool
    {
        // Нельзя переместить в самого себя или своего потомка
        return !$this->isDescendantOf($targetId, $nodeId) && $nodeId !== $targetId;
    }
}
```

---

## 🎨 Кастомизация стилей

Виджет использует CSS переменные для темизации. Переопределите их в своём CSS:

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

/* Dark theme */
[data-theme="dark"] {
    --ns-tree-bg: #1a1a1a;
    --ns-tree-border: #404040;
    --ns-tree-text: #e0e0e0;
}
```

---

## 🧪 Тестирование

После интеграции проверьте:

1. ✅ Создание root узла
2. ✅ Создание child узла
3. ✅ Редактирование узла (inline + modal)
4. ✅ Удаление узла
5. ✅ Drag & Drop (desktop)
6. ✅ Drag & Drop (mobile long-press)
7. ✅ Toggle status
8. ✅ Expand/Collapse
9. ✅ Lazy loading (если используется)
10. ✅ Persistence (состояние сохраняется при перезагрузке)

---

## 🔍 Troubleshooting

### Виджет не рендерится

Проверьте:
- Собран ли TypeScript виджет (`npm run build` в `/app/common/treeWidget`)
- Зарегистрирован ли `TreeAsset`
- Есть ли данные в `dataSource->fetchTree()`

### CRUD операции не работают

Проверьте:
- URL endpoints корректны
- CSRF токен передаётся
- Controller использует `TreeControllerTrait`
- Модель имеет `NestedSetsBehavior`

### Drag & Drop не работает на мобильных

Проверьте:
- CSS для `.ns-tree-node-drag-handle` загружен
- Нет конфликтов с другими touch handlers
- Permissions `canMove` = true

---

## 📝 License

MIT License

---

## 🤝 Contributing

Для улучшений и багфиксов создавайте pull request в основной репозиторий.

---

**Дата последнего обновления:** 2026-01-25
**Версия:** 1.0.0
**Статус:** Production Ready ✅
