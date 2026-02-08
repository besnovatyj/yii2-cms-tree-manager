<?php

declare(strict_types=1);

namespace common\treeModule\controllers;

use common\treeModule\TreeDataSource;
use common\treeModule\entities\Node;
use common\treeModule\forms\BaseTreeNodeForm;
use common\treeModule\forms\TreeNodeFormInterface;
use common\treeModule\services\TreeServiceInterface;
use ReflectionException;
use Throwable;
use Yii;
use yii\db\Exception;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * TreeControllerTrait - типовые action'ы для управления Nested Sets
 *
 * Использование:
 * ```php
 * class MenuController extends Controller
 * {
 *     use TreeControllerTrait;
 *
 *     private MenuService $service;
 *     public ?string $createFormClass = MenuItemForm::class;
 *     public ?string $updateFormClass = MenuItemForm::class;
 *
 *     public function __construct($id, $module, MenuService $service, $config = [])
 *     {
 *         $this->service = $service;
 *         parent::__construct($id, $module, $config);
 *     }
 *
 *     protected function getTreeModelClass(): string
 *     {
 *         return Menu::class;
 *     }
 *
 *     protected function getTreeService(): TreeServiceInterface
 *     {
 *         return $this->service;
 *     }
 *
 *     protected function getTreeDataSource(): TreeDataSource
 *     {
 *         return new TreeDataSource(
 *             Menu::class,
 *             function($model) {
 *                 return ['title' => $model->name, 'url' => $model->url];
 *             }
 *         );
 *     }
 * }
 * ```
 */
trait TreeControllerTrait
{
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

    /**
     * Получить класс модели для дерева
     *
     * @return class-string<Node>
     */
    abstract protected function getTreeModelClass(): string;

    /**
     * Получить TreeDataSource для дерева
     */
    abstract protected function getTreeDataSource(): TreeDataSource;

    /**
     * Получить сервис управления деревом
     *
     * @return TreeServiceInterface
     */
    abstract protected function getTreeService(): TreeServiceInterface;

    /**
     * Создать форму создания узла.
     * Дефолтная реализация, можно переопределить в контроллере.
     *
     * @param int|null $parentId ID родителя
     * @return TreeNodeFormInterface
     */
    protected function createFormInstance(?int $parentId = null): TreeNodeFormInterface
    {
        $formClass = $this->createFormClass ?? BaseTreeNodeForm::class;
        $form = new $formClass();

        // Устанавливаем parentId
        if (property_exists($form, 'parentId')) {
            $form->parentId = $parentId;
        } elseif (property_exists($form, 'rootId')) {
            $form->rootId = $parentId;
        }

        return $form;
    }

    /**
     * Создать форму редактирования узла.
     * Дефолтная реализация, можно переопределить в контроллере.
     *
     * @param Node $node Редактируемый узел
     * @return TreeNodeFormInterface
     * @throws ReflectionException
     */
    protected function updateFormInstance(Node $node): TreeNodeFormInterface
    {
        $formClass = $this->updateFormClass ?? BaseTreeNodeForm::class;

        // Если форма поддерживает инициализацию из модели (конструктор с параметром)
        if (method_exists($formClass, '__construct')) {
            $reflection = new \ReflectionClass($formClass);
            $constructor = $reflection->getConstructor();
            if ($constructor && $constructor->getNumberOfParameters() > 0) {
                // Вызываем конструктор с моделью
                return new $formClass($node);
            }
        }

        // Иначе создаем форму и заполняем атрибуты вручную
        $form = new $formClass();
        if (property_exists($form, 'nodeId')) {
            $form->nodeId = $node->id;
        }

        // Получаем родителя через репозиторий
        $parent = $this->getTreeService()->getRepository()->findParent($node);
        $parentId = $parent ? $parent->id : null;

        if (property_exists($form, 'parentId')) {
            $form->parentId = $parentId;
        } elseif (property_exists($form, 'rootId')) {
            $form->rootId = $parentId;
        }
        if (property_exists($form, 'status')) {
            $form->status = $node->status;
        }

        return $form;
    }

    /**
     * Универсальная загрузка данных в форму
     *
     * Поддерживает два формата:
     * 1. Yii2 формат: ['FormClassName' => ['field' => 'value']]
     * 2. Плоский формат: ['field' => 'value']
     *
     * @param TreeNodeFormInterface $form
     * @param array $data
     * @return bool
     */
    protected function loadFormData(TreeNodeFormInterface $form, array $data): bool
    {
        // Сначала пробуем загрузить с дефолтным formName (для серверных форм)
        if ($form->load($data)) {
            return true;
        }

        // Если не получилось, пробуем загрузить без formName (для inline виджета)
        if ($form->load($data, '')) {
            return true;
        }

        return false;
    }

    /**
     * Извлечь parentId из данных (поддерживает оба формата)
     *
     * @param array $data
     * @return int|null
     */
    protected function extractParentId(array $data): ?int
    {
        // Для inline виджета - parentId в корне
        if (isset($data['parentId']) && $data['parentId'] !== 'null' && $data['parentId'] !== '') {
            return (int)$data['parentId'];
        }

        // Для серверной формы - может быть в rootId
        if (isset($data['rootId']) && $data['rootId'] !== 'null' && $data['rootId'] !== '' && $data['rootId'] !== 0) {
            return (int)$data['rootId'];
        }

        // Ищем в вложенных данных формы
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                if (isset($value['parentId']) && $value['parentId'] !== 'null' && $value['parentId'] !== '') {
                    return (int)$value['parentId'];
                }
                if (isset($value['rootId']) && $value['rootId'] !== 'null' && $value['rootId'] !== '' && $value['rootId'] !== 0) {
                    return (int)$value['rootId'];
                }
            }
        }

        return null;
    }

    /**
     * Извлечь nodeId из данных (поддерживает оба формата)
     *
     * @param array $data
     * @return int|null
     */
    protected function extractNodeId(array $data): ?int
    {
        // Для inline виджета - id или nodeId в корне
        if (isset($data['id']) && $data['id'] !== 'null' && $data['id'] !== '' && $data['id'] !== 0) {
            return (int)$data['id'];
        }

        if (isset($data['nodeId']) && $data['nodeId'] !== 'null' && $data['nodeId'] !== '' && $data['nodeId'] !== 0) {
            return (int)$data['nodeId'];
        }

        // Ищем в вложенных данных формы (например, MenuItemForm[nodeId] или MenuItemForm[id])
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                if (isset($value['id']) && $value['id'] !== 'null' && $value['id'] !== '' && $value['id'] !== 0) {
                    return (int)$value['id'];
                }
                if (isset($value['nodeId']) && $value['nodeId'] !== 'null' && $value['nodeId'] !== '' && $value['nodeId'] !== 0) {
                    return (int)$value['nodeId'];
                }
            }
        }

        return null;
    }

    /**
     * Отрендерить форму создания узла
     *
     * @param int|null $parentId ID родительского узла
     * @return string HTML формы
     */
    protected function renderCreateForm(?int $parentId): string
    {
        throw new \BadMethodCallException('Method renderCreateForm() must be implemented when using serverForms');
    }

    /**
     * Отрендерить форму редактирования узла
     *
     * @param Node $node
     * @param int|string $parentId
     * @return string HTML формы
     */
    protected function renderEditForm(Node $node, $parentId): string
    {
        throw new \BadMethodCallException('Method renderEditForm() must be implemented when using serverForms');
    }

    /**
     * Action: загрузить дочерние узлы (lazy loading)
     *
     * @param int $id ID родительского узла
     * @return array
     */
    public function actionLoadChildren(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $dataSource = $this->getTreeDataSource();
        $children = $dataSource->loadChildren($id);

        return [
            'success' => true,
            'children' => $children,
        ];
    }

    /**
     * Action: создать узел
     *
     * @return array
     * @throws BadRequestHttpException
     * @throws Exception|NotFoundHttpException
     */
    public function actionCreate(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $data = Yii::$app->request->post();

        if (empty($data)) {
            throw new BadRequestHttpException('No data provided');
        }

        // Создаем форму
        $parentId = $this->extractParentId($data);
        $form = $this->createFormInstance($parentId);

        // Загружаем данные и валидируем
        if (!$this->loadFormData($form, $data) || !$form->validate()) {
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

            // Возвращаем патч для обновления дерева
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

    /**
     * Action: обновить узел
     *
     * @param int $id
     * @return array
     * @throws NotFoundHttpException
     * @throws BadRequestHttpException
     * @throws Exception
     */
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
            if (!$this->loadFormData($form, $data) || !$form->validate()) {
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

    /**
     * Action: удалить узел
     *
     * @param int $id
     * @return array
     * @throws Throwable
     */
    public function actionDelete(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        try {
            $service = $this->getTreeService();
            $repo = $service->getRepository();
            $node = $service->getNode($id);

            // Читаем режим удаления из POST
            $mode = Yii::$app->request->post('mode', 'subtree');

            if ($mode === 'reparent') {
                // Для reparent: собираем ID удаляемого узла и готовим обновлённые данные потомков
                $removedIds = [$node->id];

                // Удаляем через сервис (режим reparent)
                $service->deleteNode($id, 'reparent');

                // Загружаем обновлённые узлы из дерева
                $modelClass = $this->getTreeModelClass();
                $updatedNodes = $modelClass::find()
                    ->andWhere(['tree' => $node->tree])
                    ->orderBy(['lft' => SORT_ASC])
                    ->all();

                return [
                    'success' => true,
                    'patch' => [
                        'removedNodeIds' => $removedIds,
                        'updatedNodes' => array_map(
                            [$this->getTreeDataSource(), 'modelToDto'],
                            $updatedNodes
                        ),
                    ],
                ];
            }

            // Режим subtree: собираем ID удаляемых узлов (включая потомков)
            $descendants = $repo->findDescendants($node, null, true);
            $removedIds = array_map(function ($n) {
                return $n->id;
            }, $descendants);

            // Удаляем через сервис (режим 'subtree' - с потомками)
            $service->deleteNode($id, 'subtree');

            return [
                'success' => true,
                'patch' => [
                    'removedNodeIds' => $removedIds,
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

    /**
     * Action: переместить узел
     *
     * @return array
     * @throws BadRequestHttpException
     * @throws NotFoundHttpException
     * @throws Exception
     */
    public function actionMove(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $data = Yii::$app->request->post();

        $nodeId = $this->extractNodeId($data);

        if (!$nodeId) {
            throw new BadRequestHttpException('nodeId is required');
        }

        try {
            $service = $this->getTreeService();
            $repo = $service->getRepository();
            $node = $service->getNode($nodeId);

            // Сохраняем старое дерево до перемещения
            $oldTreeId = $node->tree;

            // Нормализуем пустые строки в null
            $targetParentId = !empty($data['targetParentId']) ? (int)$data['targetParentId'] : null;
            $position = $data['position'] ?? 'inside';
            $referenceId = !empty($data['referenceId']) ? (int)$data['referenceId'] : null;

            // Определяем, будет ли это сортировка корней
            $isRootSort = false;
            if (($position === 'before' || $position === 'after') && $referenceId !== null) {
                $reference = $repo->findOne($referenceId);
                $isRootSort = $reference
                    && $repo->isRoot($node)
                    && $repo->isRoot($reference)
                    && $repo->getColumns()->hasSortableRoots();
            }

            Yii::debug([
                'action' => 'move',
                'nodeId' => $nodeId,
                'targetParentId' => $targetParentId,
                'position' => $position,
                'referenceId' => $referenceId,
                'oldTreeId' => $oldTreeId,
                'isRootSort' => $isRootSort,
                'raw_data' => $data
            ], 'tree-widget');

            // Перемещаем через сервис
            $node = $service->moveNode($nodeId, $targetParentId, $position, $referenceId);

            // Генерируем патч
            if ($isRootSort) {
                $patch = $this->generatePatchAfterRootSort();
            } else {
                $patch = $this->generatePatchAfterMove($node, $oldTreeId);
            }

            return [
                'success' => true,
                'patch' => $patch,
            ];

        } catch (\Exception $e) {
            Yii::error($e->getMessage(), __METHOD__);
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Action: переключить статус узла
     *
     * @param int $id
     * @return array
     */
    public function actionToggleStatus(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        try {
            $service = $this->getTreeService();

            // Переключаем статус через сервис
            $node = $service->toggleStatus($id);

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

    /**
     * Action: проверить целостность дерева
     *
     * @return array
     */
    public function actionCheckIntegrity(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        /** @var $modelClass Node */
        $modelClass = $this->getTreeModelClass();

        // Простая проверка: нет ли дублирующихся lft/rgt
        $duplicates = $modelClass::find()
            ->select(['lft', 'rgt', 'tree', 'COUNT(*) as cnt'])
            ->groupBy(['lft', 'rgt', 'tree'])
            ->having('cnt > 1')
            ->asArray()
            ->all();

        if (!empty($duplicates)) {
            return [
                'success' => false,
                'errors' => ['Found duplicate lft/rgt values'],
                'details' => $duplicates,
            ];
        }

        return [
            'success' => true,
            'message' => 'Tree integrity is OK',
        ];
    }

    /**
     * Сгенерировать патч после создания узла
     *
     * @param Node $node
     * @return array
     */
    protected function generatePatchAfterCreate(Node $node): array
    {
        // После создания узла могли измениться lft/rgt у других узлов
        // Для простоты возвращаем все узлы того же дерева
        /** @var $modelClass Node */
        $modelClass = $this->getTreeModelClass();

        $affectedNodes = $modelClass::find()
            ->andWhere(['tree' => $node->tree])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        return [
            'updatedNodes' => array_map(
                [$this->getTreeDataSource(), 'modelToDto'],
                $affectedNodes
            ),
        ];
    }

    /**
     * Сгенерировать патч после перемещения узла
     *
     * @param Node $node Узел после перемещения (с обновлёнными данными)
     * @param int $oldTreeId ID дерева до перемещения
     * @return array
     */
    protected function generatePatchAfterMove(Node $node, int $oldTreeId): array
    {
        // После move изменяются узлы в обоих деревьях (старом и новом)
        $modelClass = $this->getTreeModelClass();

        $affectedNodes = [];

        // Добавляем узлы из нового дерева (где теперь находится узел)
        /** @var $modelClass Node */
        $newTreeNodes = $modelClass::find()
            ->andWhere(['tree' => $node->tree])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        $affectedNodes = array_merge($affectedNodes, $newTreeNodes);

        // Если узел переместился между деревьями, добавляем узлы из старого дерева
        if ($oldTreeId !== $node->tree) {
            $oldTreeNodes = $modelClass::find()
                ->andWhere(['tree' => $oldTreeId])
                ->orderBy(['lft' => SORT_ASC])
                ->all();

            $affectedNodes = array_merge($affectedNodes, $oldTreeNodes);
        }

        return [
            'updatedNodes' => array_map(
                [$this->getTreeDataSource(), 'modelToDto'],
                $affectedNodes
            ),
        ];
    }

    /**
     * Сгенерировать патч после сортировки корней
     *
     * Загружает все корни с обновлёнными sort_order и возвращает их как updatedNodes.
     *
     * @return array
     */
    protected function generatePatchAfterRootSort(): array
    {
        $modelClass = $this->getTreeModelClass();

        /** @var $modelClass Node */
        $roots = $modelClass::find()
            ->andWhere(['depth' => 0])
            ->orderBy(['sort_order' => SORT_ASC])
            ->all();

        return [
            'updatedNodes' => array_map(
                [$this->getTreeDataSource(), 'modelToDto'],
                $roots
            ),
        ];
    }

    /**
     * Action: получить HTML форму для создания/редактирования
     *
     * @return array
     * @throws NotFoundHttpException|BadRequestHttpException
     */
    public function actionGetForm(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $mode = Yii::$app->request->get('mode');
        $nodeId = Yii::$app->request->get('nodeId');
        $parentId = Yii::$app->request->get('parentId');

        if ($mode === 'create') {
            $html = $this->renderCreateForm($parentId !== '' ? (int)$parentId : null);
            $title = 'Create Node';
        } elseif ($mode === 'edit') {
            if (!$nodeId) {
                throw new BadRequestHttpException('nodeId is required for edit mode');
            }

            /** @var $modelClass Node */
            $modelClass = $this->getTreeModelClass();
            $node = $modelClass::findOne($nodeId);

            if (!$node) {
                throw new NotFoundHttpException('Node not found');
            }

            $html = $this->renderEditForm($node, $parentId);
            $title = 'Edit Node';
        } else {
            throw new BadRequestHttpException('Invalid mode');
        }

        return [
            'html' => $html,
            'title' => $title,
        ];
    }

    /**
     * Action: отправить форму создания/редактирования
     *
     * @return array
     * @throws NotFoundHttpException
     * @throws BadRequestHttpException
     * @throws Exception
     */
    public function actionSubmitForm(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $data = Yii::$app->request->post();
        $mode = $data['mode'] ?? null;

        if ($mode === 'create') {
            return $this->actionCreate();
        } elseif ($mode === 'edit') {
            $id = $this->extractNodeId($data);
            if (!$id) {
                throw new BadRequestHttpException('id is required for edit mode');
            }
            return $this->actionUpdate($id);
        } else {
            throw new BadRequestHttpException('Invalid mode');
        }
    }
}
