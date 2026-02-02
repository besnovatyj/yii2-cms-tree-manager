# План рефакторинга TreeModule для работы с Form моделями и Service слоем

## Контекст

**Проблема**: Текущая реализация `app/common/treeModule` использует прямое взаимодействие с ActiveRecord моделями:
- Контроллер напрямую вызывает `$node->save(false)` без валидации
- Нет слоя Service для бизнес-логики
- Отсутствуют Form модели для валидации входных данных
- Нарушается архитектура Controller-Service-Repository проекта

**Решение**: Интегрировать Form модели и Service слой, сохранив удобство использования через конфигурацию.

**Выбранный подход**:
1. Гибридный подход - параметры конфигурации + возможность override
2. Обязательный Service слой (Controller → Service → Repository → Entity)
3. Trait с дефолтной реализацией + переопределение для сложных случаев

---

## Архитектура решения

### 1. Структура компонентов

```
app/common/treeModule/
├── controllers/
│   └── TreeControllerTrait.php         # Обновленный trait с формами
├── services/
│   ├── TreeServiceInterface.php        # Интерфейс сервиса
│   └── TreeServiceTrait.php            # Trait для сервисов
├── forms/
│   ├── TreeNodeFormInterface.php       # Интерфейс формы
│   ├── BaseTreeNodeForm.php            # Базовая форма (default)
│   ├── CreateNodeForm.php              # Форма создания
│   └── UpdateNodeForm.php              # Форма редактирования
├── TreeDataSource.php                   # Без изменений
├── TreeWidget.php                       # Добавить конфигурацию форм
└── TreeModuleConfig.php                 # Расширить конфигурацию
```

### 2. Граф зависимостей

```
TreeWidget (View)
    ↓ config
WidgetController (Backend)
    ├── uses TreeControllerTrait
    ├── depends on MenuService (injected)
    └── config: $createFormClass, $updateFormClass
        ↓
MenuService
    ├── implements TreeServiceInterface
    ├── uses TreeServiceTrait
    └── depends on MenuRepository
        ↓
MenuRepository
    └── works with Menu Entity (AR)
        ↓
Menu::create() / $menu->edit()
```

---

## Детальный план реализации

### Фаза 1: Создание базовых интерфейсов и Form классов

#### 1.1 TreeNodeFormInterface
**Файл**: `app/common/treeModule/forms/TreeNodeFormInterface.php`

```php
<?php

namespace common\treeModule\forms;

use yii\base\Model;

/**
 * Интерфейс формы узла дерева
 */
interface TreeNodeFormInterface
{
    /**
     * ID узла (null для создания, int для редактирования)
     */
    public function getNodeId(): ?int;

    /**
     * ID родительского узла
     */
    public function getParentId(): ?int;

    /**
     * Статус узла
     */
    public function getStatus(): int;

    /**
     * Получить Model для валидации
     */
    public function getModel(): Model;

    /**
     * Загрузить данные
     */
    public function load($data, $formName = null): bool;

    /**
     * Валидировать
     */
    public function validate($attributeNames = null, $clearErrors = true): bool;

    /**
     * Получить ошибки
     */
    public function getErrors($attribute = null);

    /**
     * Получить все данные формы как массив
     */
    public function toArray(): array;
}
```

#### 1.2 BaseTreeNodeForm
**Файл**: `app/common/treeModule/forms/BaseTreeNodeForm.php`

Базовая минимальная форма для дефолтного использования:

```php
<?php

namespace common\treeModule\forms;

use yii\base\Model;

/**
 * Базовая форма узла дерева (минимальная реализация)
 */
class BaseTreeNodeForm extends Model implements TreeNodeFormInterface
{
    public ?int $nodeId = null;
    public ?int $parentId = null;
    public string $title = '';
    public int $status = 1;

    public function rules(): array
    {
        return [
            [['title'], 'required'],
            [['nodeId', 'parentId', 'status'], 'integer'],
            [['title'], 'string', 'max' => 255],
            [['status'], 'in', 'range' => [0, 1]],
        ];
    }

    public function getNodeId(): ?int { return $this->nodeId; }
    public function getParentId(): ?int { return $this->parentId; }
    public function getStatus(): int { return $this->status; }
    public function getModel(): Model { return $this; }

    public function toArray(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'parentId' => $this->parentId,
            'title' => $this->title,
            'status' => $this->status,
        ];
    }
}
```

#### 1.3 CreateNodeForm & UpdateNodeForm
**Файлы**: `app/common/treeModule/forms/{Create,Update}NodeForm.php`

Наследуют `BaseTreeNodeForm`, добавляют специфичные поля если нужно.

---

### Фаза 2: Создание TreeServiceInterface и TreeServiceTrait

#### 2.1 TreeServiceInterface
**Файл**: `app/common/treeModule/services/TreeServiceInterface.php`

```php
<?php

namespace common\treeModule\services;

use common\treeModule\entities\Node;
use common\treeModule\forms\TreeNodeFormInterface;

/**
 * Интерфейс сервиса управления деревом
 */
interface TreeServiceInterface
{
    /**
     * Создать узел из формы
     *
     * @param TreeNodeFormInterface $form
     * @return Node
     */
    public function createNode(TreeNodeFormInterface $form): Node;

    /**
     * Обновить узел из формы
     *
     * @param TreeNodeFormInterface $form
     * @return Node
     */
    public function updateNode(TreeNodeFormInterface $form): Node;

    /**
     * Удалить узел
     *
     * @param int $nodeId
     * @param string $mode 'subtree' или 'reparent'
     * @return void
     */
    public function deleteNode(int $nodeId, string $mode = 'subtree'): void;

    /**
     * Переместить узел
     *
     * @param int $nodeId
     * @param int|null $targetParentId
     * @param string $position 'inside', 'before', 'after'
     * @param int|null $referenceId
     * @return Node
     */
    public function moveNode(
        int $nodeId,
        ?int $targetParentId,
        string $position,
        ?int $referenceId = null
    ): Node;

    /**
     * Переключить статус узла
     *
     * @param int $nodeId
     * @return Node
     */
    public function toggleStatus(int $nodeId): Node;

    /**
     * Получить узел по ID
     *
     * @param int $nodeId
     * @return Node
     */
    public function getNode(int $nodeId): Node;
}
```

#### 2.2 TreeServiceTrait
**Файл**: `app/common/treeModule/services/TreeServiceTrait.php`

Trait с реализацией общих операций:

```php
<?php

namespace common\treeModule\services;

use common\treeModule\entities\Node;
use common\treeModule\forms\TreeNodeFormInterface;
use Yii;

/**
 * Trait для сервисов управления деревом
 *
 * Предоставляет готовые реализации CRUD операций.
 * Требует реализации abstract методов для создания/редактирования сущностей.
 */
trait TreeServiceTrait
{
    /**
     * Получить класс AR модели
     */
    abstract protected function getModelClass(): string;

    /**
     * Создать сущность из формы (бизнес-логика создания)
     *
     * @param TreeNodeFormInterface $form
     * @return Node
     */
    abstract protected function createEntity(TreeNodeFormInterface $form): Node;

    /**
     * Обновить сущность из формы (бизнес-логика обновления)
     *
     * @param Node $node
     * @param TreeNodeFormInterface $form
     * @return Node
     */
    abstract protected function updateEntity(Node $node, TreeNodeFormInterface $form): Node;

    /**
     * Получить узел по ID (из репозитория)
     */
    abstract public function getNode(int $nodeId): Node;

    /**
     * Создать узел из формы
     */
    public function createNode(TreeNodeFormInterface $form): Node
    {
        if (!$form->validate()) {
            throw new \DomainException('Form validation failed: ' . json_encode($form->getErrors()));
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Создаем сущность через abstract метод
            $node = $this->createEntity($form);

            // Сохраняем в дереве
            $parentId = $form->getParentId();
            if ($parentId === null) {
                $node->makeRoot();
            } else {
                $modelClass = $this->getModelClass();
                $parent = $modelClass::findOne($parentId);
                if (!$parent) {
                    throw new \DomainException("Parent node not found: {$parentId}");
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
            throw new \DomainException('Form validation failed: ' . json_encode($form->getErrors()));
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
                // Удалить с потомками
                $node->deleteWithChildren();
            } else {
                // Reparent - переместить потомков к родителю
                foreach ($node->children()->all() as $child) {
                    if ($node->isRoot()) {
                        $child->makeRoot();
                    } else {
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
                if ($targetParentId === null) {
                    $node->makeRoot();
                } else {
                    $parent = $modelClass::findOne($targetParentId);
                    if (!$parent) {
                        throw new \DomainException("Parent not found: {$targetParentId}");
                    }
                    $node->appendTo($parent);
                }
            } else {
                if ($referenceId === null) {
                    throw new \InvalidArgumentException('referenceId required for before/after');
                }

                $reference = $modelClass::findOne($referenceId);
                if (!$reference) {
                    throw new \DomainException("Reference node not found: {$referenceId}");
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
}
```

---

### Фаза 3: Обновление TreeControllerTrait

#### 3.1 Добавление конфигурации форм
**Файл**: `app/common/treeModule/controllers/TreeControllerTrait.php`

**Новые свойства (опциональные, с дефолтами):**

```php
/**
 * Класс формы создания узла
 * @var string|null
 */
public ?string $createFormClass = null;

/**
 * Класс формы редактирования узла
 * @var string|null
 */
public ?string $updateFormClass = null;
```

**Новые abstract методы:**

```php
/**
 * Получить сервис управления деревом
 *
 * @return TreeServiceInterface
 */
abstract protected function getTreeService(): TreeServiceInterface;
```

**Методы создания форм (с дефолтной реализацией):**

```php
/**
 * Создать форму создания узла
 *
 * @param int|null $parentId ID родителя
 * @return TreeNodeFormInterface
 */
protected function createFormInstance(?int $parentId = null): TreeNodeFormInterface
{
    $formClass = $this->createFormClass ?? BaseTreeNodeForm::class;
    $form = new $formClass();
    $form->parentId = $parentId;
    return $form;
}

/**
 * Создать форму редактирования узла
 *
 * @param Node $node Редактируемый узел
 * @return TreeNodeFormInterface
 */
protected function updateFormInstance(Node $node): TreeNodeFormInterface
{
    $formClass = $this->updateFormClass ?? BaseTreeNodeForm::class;

    // Если форма поддерживает инициализацию из модели
    if (method_exists($formClass, '__construct')) {
        $reflection = new \ReflectionClass($formClass);
        $constructor = $reflection->getConstructor();
        if ($constructor && $constructor->getNumberOfParameters() > 0) {
            return new $formClass($node);
        }
    }

    // Иначе создаем форму и заполняем атрибуты
    $form = new $formClass();
    $form->nodeId = $node->id;
    $form->parentId = $node->parentId;
    $form->status = $node->status;
    // ... другие атрибуты

    return $form;
}
```

#### 3.2 Обновление actions

**actionCreate() - работа через сервис и форму:**

```php
public function actionCreate(): array
{
    Yii::$app->response->format = Response::FORMAT_JSON;

    $data = Yii::$app->request->post();
    if (empty($data)) {
        throw new BadRequestHttpException('No data provided');
    }

    // Создаем форму
    $parentId = isset($data['parentId']) && $data['parentId'] !== 'null'
        ? (int)$data['parentId']
        : null;
    $form = $this->createFormInstance($parentId);

    // Загружаем данные и валидируем
    if (!$form->load($data, '') || !$form->validate()) {
        return [
            'success' => false,
            'errors' => $form->getErrors(),
            'message' => 'Validation failed',
        ];
    }

    try {
        // Создаем через сервис
        $service = $this->getTreeService();
        $node = $service->createNode($form);

        // Возвращаем патч
        return [
            'success' => true,
            'node' => $this->getTreeDataSource()->modelToDto($node),
            'patch' => $this->generatePatchAfterCreate($node),
        ];

    } catch (\Exception $e) {
        Yii::error($e->getMessage(), __METHOD__);
        return [
            'success' => false,
            'message' => $e->getMessage(),
        ];
    }
}
```

**actionUpdate() - аналогично через форму:**

```php
public function actionUpdate(int $id): array
{
    Yii::$app->response->format = Response::FORMAT_JSON;

    $data = Yii::$app->request->post();
    if (empty($data)) {
        throw new BadRequestHttpException('No data provided');
    }

    try {
        $service = $this->getTreeService();
        $node = $service->getNode($id);

        // Создаем форму с данными узла
        $form = $this->updateFormInstance($node);

        // Загружаем новые данные
        if (!$form->load($data, '') || !$form->validate()) {
            return [
                'success' => false,
                'errors' => $form->getErrors(),
                'message' => 'Validation failed',
            ];
        }

        // Обновляем через сервис
        $node = $service->updateNode($form);

        return [
            'success' => true,
            'node' => $this->getTreeDataSource()->modelToDto($node),
            'patch' => [
                'updatedNodes' => [$this->getTreeDataSource()->modelToDto($node)],
            ],
        ];

    } catch (\Exception $e) {
        Yii::error($e->getMessage(), __METHOD__);
        return [
            'success' => false,
            'message' => $e->getMessage(),
        ];
    }
}
```

**actionDelete(), actionMove(), actionToggleStatus() - через сервис:**

```php
public function actionDelete(int $id): array
{
    // ...
    $service = $this->getTreeService();
    $service->deleteNode($id, $mode);
    // ...
}

public function actionMove(): array
{
    // ...
    $service = $this->getTreeService();
    $node = $service->moveNode($nodeId, $targetParentId, $position, $referenceId);
    // ...
}

public function actionToggleStatus(int $id): array
{
    // ...
    $service = $this->getTreeService();
    $node = $service->toggleStatus($id);
    // ...
}
```

#### 3.3 Удаление старых abstract методов

Удалить:
- `createNodeFromRequest(array $data): Node`
- `updateNodeFromRequest(Node $node, array $data): void`

Они больше не нужны, так как вся логика в сервисе.

---

### Фаза 4: Обновление TreeWidget и TreeModuleConfig

#### 4.1 TreeWidget
**Файл**: `app/common/treeModule/TreeWidget.php`

Добавить опциональную конфигурацию форм:

```php
/**
 * @var array|null Конфигурация форм
 * [
 *     'createFormClass' => MenuItemForm::class,
 *     'updateFormClass' => MenuItemForm::class,
 * ]
 */
public ?array $forms = null;
```

В `buildConfig()`:

```php
if ($this->forms !== null) {
    $config['forms'] = $this->forms;
}
```

#### 4.2 TreeModuleConfig
**Файл**: `app/common/treeModule/TreeModuleConfig.php`

Добавить в конфигурацию модулей:

```php
'modules' => [
    'menu' => [
        'modelClass' => Menu::class,
        'serviceClass' => MenuService::class,  // NEW
        'forms' => [                            // NEW
            'createFormClass' => MenuItemForm::class,
            'updateFormClass' => MenuItemForm::class,
        ],
        'endpoints' => [...],
        'permissions' => [...],
    ],
]
```

---

### Фаза 5: Пример использования в модуле Menu

#### 5.1 MenuService обновление
**Файл**: `app/modules/menu/services/MenuService.php`

```php
<?php

namespace modules\menu\services;

use common\treeModule\services\TreeServiceInterface;
use common\treeModule\services\TreeServiceTrait;
use common\treeModule\forms\TreeNodeFormInterface;
use common\treeModule\entities\Node;
use modules\menu\entities\Menu;
use modules\menu\repositories\MenuRepository;

class MenuService implements TreeServiceInterface
{
    use TreeServiceTrait;

    private MenuRepository $menuRepo;

    public function __construct()
    {
        $this->menuRepo = new MenuRepository();
    }

    protected function getModelClass(): string
    {
        return Menu::class;
    }

    /**
     * Создать Menu из формы
     */
    protected function createEntity(TreeNodeFormInterface $form): Node
    {
        return Menu::create(
            $form->name,
            $form->name_addon ?? '',
            $form->encode ?? 1,
            $form->url ?? '',
            $form->slug ?? Inflector::slug($form->name),
            $form->status,
            $form->active_string ?? '',
        );
    }

    /**
     * Обновить Menu из формы
     */
    protected function updateEntity(Node $node, TreeNodeFormInterface $form): Node
    {
        /** @var Menu $node */
        $node->edit(
            $form->name,
            $form->name_addon ?? $node->name_addon,
            $form->encode ?? $node->encode,
            $form->url ?? $node->url,
            $form->slug ?? $node->slug,
            $form->status,
            $form->active_string ?? $node->active_string,
        );

        return $node;
    }

    /**
     * Получить узел
     */
    public function getNode(int $nodeId): Node
    {
        return $this->menuRepo->get($nodeId);
    }
}
```

#### 5.2 MenuItemForm обновление
**Файл**: `app/modules/menu/forms/backend/MenuItemForm.php`

```php
<?php

namespace modules\menu\forms\backend;

use common\treeModule\forms\TreeNodeFormInterface;
use modules\menu\entities\Menu;
use yii\base\Model;

class MenuItemForm extends Model implements TreeNodeFormInterface
{
    public ?int $nodeId = null;
    public ?int $rootId = null;  // parentId
    public string $name = '';
    public string $name_addon = '';
    public int $encode = 0;
    public string $url = '';
    public string $slug = '';
    public int $status = 0;
    public string $active_string = '';

    public function __construct(Menu $menu = null, $config = [])
    {
        if ($menu !== null) {
            $this->nodeId = $menu->id;
            $this->rootId = $menu->parentId;
            $this->name = $menu->name;
            $this->name_addon = $menu->name_addon;
            $this->encode = $menu->encode;
            $this->url = $menu->url;
            $this->slug = $menu->slug;
            $this->status = $menu->status;
            $this->active_string = $menu->active_string;
        }

        parent::__construct($config);
    }

    public function rules(): array
    {
        return [
            [['name', 'status', 'rootId'], 'required'],
            [['name', 'name_addon', 'slug', 'url', 'active_string'], 'string', 'max' => 255],
            [['status', 'rootId', 'encode'], 'integer'],
            ['status', 'in', 'range' => [0, 1]],
            ['encode', 'boolean'],
            // ... другие правила
        ];
    }

    // Реализация интерфейса
    public function getNodeId(): ?int { return $this->nodeId; }
    public function getParentId(): ?int { return $this->rootId; }
    public function getStatus(): int { return $this->status; }
    public function getModel(): Model { return $this; }

    public function toArray(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'parentId' => $this->rootId,
            'name' => $this->name,
            'status' => $this->status,
            // ...
        ];
    }
}
```

#### 5.3 WidgetController обновление
**Файл**: `app/modules/menu/controllers/backend/WidgetController.php`

```php
<?php

namespace modules\menu\controllers\backend;

use common\components\controller\BaseController;
use common\treeModule\controllers\TreeControllerTrait;
use common\treeModule\services\TreeServiceInterface;
use common\treeModule\TreeDataSource;
use modules\menu\entities\Menu;
use modules\menu\services\MenuService;
use modules\menu\forms\backend\MenuItemForm;

class WidgetController extends BaseController
{
    use TreeControllerTrait;

    private MenuService $service;

    // Конфигурация форм
    public ?string $createFormClass = MenuItemForm::class;
    public ?string $updateFormClass = MenuItemForm::class;

    public function __construct($id, $module, MenuService $service, $config = [])
    {
        $this->service = $service;
        parent::__construct($id, $module, $config);
    }

    public function actionIndex(): string
    {
        return $this->render('index', [
            'title' => 'Menu Management',
        ]);
    }

    // Реализация abstract методов
    protected function getTreeModelClass(): string
    {
        return Menu::class;
    }

    protected function getTreeService(): TreeServiceInterface
    {
        return $this->service;
    }

    protected function getTreeDataSource(): TreeDataSource
    {
        return new TreeDataSource(
            Menu::class,
            function (Menu $model) {
                return [
                    'id' => $model->id,
                    'title' => $model->name,
                    'url' => $model->url,
                    'slug' => $model->slug,
                ];
            }
        );
    }

    // Серверные формы (опционально)
    protected function renderCreateForm(?int $parentId): string
    {
        $model = new MenuItemForm();
        $model->rootId = $parentId;
        return $this->renderAjax('_form', ['model' => $model]);
    }

    protected function renderEditForm(Node $node): string
    {
        $model = new MenuItemForm($node);
        return $this->renderAjax('_form', ['model' => $model]);
    }
}
```

#### 5.4 View обновление
**Файл**: `app/modules/menu/views/backend/widget/index.php`

```php
<?= TreeWidget::widget([
    'dataSource' => new TreeDataSource(
        Menu::class,
        function (Menu $model) {
            return [
                'title' => $model->name,
                'url' => $model->url,
                'slug' => $model->slug,
            ];
        }
    ),
    'endpoints' => [
        'loadChildren' => Url::to(['/menu/backend/widget/load-children']),
        'createNode' => Url::to(['/menu/backend/widget/create']),
        'updateNode' => Url::to(['/menu/backend/widget/update']),
        'deleteNode' => Url::to(['/menu/backend/widget/delete']),
        'moveNode' => Url::to(['/menu/backend/widget/move']),
        'toggleStatus' => Url::to(['/menu/backend/widget/toggle-status']),
    ],
    'forms' => [
        'createFormClass' => MenuItemForm::class,
        'updateFormClass' => MenuItemForm::class,
    ],
    'serverForms' => [
        'enabled' => true,
        'display' => 'modal',
        'errorStrategy' => 'both',
        'operations' => [
            'create' => true,
            'edit' => true,
        ],
        'getFormUrl' => Url::to(['/menu/backend/widget/get-form']),
        'submitFormUrl' => Url::to(['/menu/backend/widget/submit-form']),
    ],
    'permissions' => [
        'canCreate' => true,
        'canUpdate' => true,
        'canDelete' => true,
        'canMove' => true,
        'canToggleStatus' => true,
    ],
]) ?>
```

---

## Миграционный путь

### Вариант 1: Постепенная миграция (рекомендуется)

1. **Шаг 1**: Создать новые интерфейсы и базовые формы
2. **Шаг 2**: Добавить TreeServiceInterface и TreeServiceTrait
3. **Шаг 3**: Обновить TreeControllerTrait для поддержки обоих подходов:
   - Если указан `getTreeService()` - использовать новый подход с формами
   - Иначе - использовать старый подход с `createNodeFromRequest()`
4. **Шаг 4**: Мигрировать модули по одному
5. **Шаг 5**: Удалить старый код когда все модули мигрированы

### Вариант 2: Полная замена

1. Реализовать все изменения сразу
2. Обновить все использующие модули
3. Удалить deprecated методы

**Рекомендация**: Использовать Вариант 1 для минимизации рисков.

---

## Преимущества нового подхода

1. **Валидация данных** - все входные данные валидируются через Form модели
2. **Соблюдение архитектуры** - Controller → Service → Repository → Entity
3. **Переиспользование** - Service слой можно использовать из разных контроллеров
4. **Тестируемость** - легко мокировать Service в тестах
5. **Гибкость** - можно переопределить любой метод в конкретном контроллере
6. **Обратная совместимость** - через гибридный подход
7. **Безопасность** - нет `save(false)`, всегда идет через валидацию

---

## Критические файлы для изменения

1. `app/common/treeModule/forms/TreeNodeFormInterface.php` - **NEW**
2. `app/common/treeModule/forms/BaseTreeNodeForm.php` - **NEW**
3. `app/common/treeModule/services/TreeServiceInterface.php` - **NEW**
4. `app/common/treeModule/services/TreeServiceTrait.php` - **NEW**
5. `app/common/treeModule/controllers/TreeControllerTrait.php` - **MODIFY**
6. `app/common/treeModule/TreeWidget.php` - **MODIFY** (добавить $forms)
7. `app/modules/menu/services/MenuService.php` - **MODIFY**
8. `app/modules/menu/forms/backend/MenuItemForm.php` - **MODIFY** (implements interface)
9. `app/modules/menu/controllers/backend/WidgetController.php` - **MODIFY**

---

## Верификация

### 1. Unit тесты сервисов

```php
class MenuServiceTest extends TestCase
{
    public function testCreateNode()
    {
        $form = new MenuItemForm();
        $form->name = 'Test Menu';
        $form->status = 1;
        $form->parentId = null;

        $service = new MenuService();
        $node = $service->createNode($form);

        $this->assertNotNull($node->id);
        $this->assertEquals('Test Menu', $node->name);
        $this->assertEquals(1, $node->status);
    }
}
```

### 2. Функциональные тесты контроллера

```php
class WidgetControllerTest extends TestCase
{
    public function testActionCreate()
    {
        $response = $this->post('/menu/backend/widget/create', [
            'name' => 'Test Menu',
            'status' => 1,
        ]);

        $this->assertEquals(200, $response->statusCode);
        $data = json_decode($response->content, true);
        $this->assertTrue($data['success']);
        $this->assertNotNull($data['node']['id']);
    }
}
```

### 3. E2E тестирование через TypeScript виджет

1. Открыть страницу с виджетом
2. Создать новый узел через inline форму
3. Проверить что узел появился в дереве
4. Редактировать узел через серверную форму
5. Проверить что изменения применились
6. Переместить узел через drag & drop
7. Проверить что перемещение работает
8. Удалить узел
9. Проверить что узел удален

### 4. Проверка валидации

1. Попытаться создать узел с пустым именем
2. Проверить что вернулась ошибка валидации
3. Проверить что форма показывает ошибки

---

## Риски и митигация

| Риск | Вероятность | Воздействие | Митигация |
|------|-------------|-------------|-----------|
| Ломание существующего кода | Средняя | Высокое | Постепенная миграция, обратная совместимость |
| Сложность миграции | Низкая | Среднее | Детальная документация, примеры |
| Performance регрессия | Низкая | Низкое | Профилирование, оптимизация |
| Проблемы с валидацией | Средняя | Среднее | Тщательное тестирование форм |

---

## Альтернативные подходы (не выбраны)

### Альтернатива 1: Адаптер паттерн
Создать адаптер между AR и формами. **Отклонено**: избыточная сложность.

### Альтернатива 2: Только формы, без Service слоя
Контроллер работает с формами напрямую. **Отклонено**: нарушает архитектуру проекта.

### Альтернатива 3: Использовать DTO вместо Form
Создать DTO классы вместо Form моделей. **Отклонено**: дублирование валидации.

---

## Заключение

Предложенное решение:
- ✅ Соблюдает архитектуру Controller-Service-Repository
- ✅ Использует Form модели для валидации
- ✅ Сохраняет удобство конфигурации
- ✅ Обеспечивает гибкость через override методов
- ✅ Обратно совместимо через постепенную миграцию
- ✅ Легко тестируется
- ✅ Масштабируется на другие модули

Готово к реализации после утверждения.
