<?php

declare(strict_types=1);

namespace common\treeModule\controllers;

use common\treeModule\TreeDataSource;
use common\treeModule\entities\Node;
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
 *     protected function getTreeModelClass(): string
 *     {
 *         return Menu::class;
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
 *
 *     protected function createNodeFromRequest(array $data): ActiveRecord
 *     {
 *         return Menu::createMenuItem(
 *             $data['name'],
 *             $data['url'],
 *             $data['status'] ?? 1
 *         );
 *     }
 *
 *     protected function updateNodeFromRequest(ActiveRecord $node, array $data): void
 *     {
 *         $node->editMenuItem($data['name'], $data['url'], $data['status'] ?? 1);
 *     }
 * }
 * ```
 */
trait TreeControllerTrait
{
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
     * Создать узел из данных запроса
     *
     * @param array $data Данные из POST
     * @return Node
     */
    abstract protected function createNodeFromRequest(array $data): Node;

    /**
     * Обновить узел из данных запроса
     *
     * @param Node $node
     * @param array $data Данные из POST
     */
    abstract protected function updateNodeFromRequest(Node $node, array $data): void;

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
     * @return string HTML формы
     */
    protected function renderEditForm(Node $node): string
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

        $node = $this->createNodeFromRequest($data);

        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Если указан parentId, добавляем как child
            if (isset($data['parentId']) && $data['parentId'] !== 'null') {
                /** @var $modelClass Node */
                $modelClass = $this->getTreeModelClass();
                $parent = $modelClass::findOne($data['parentId']);

                if (!$parent) {
                    throw new NotFoundHttpException('Parent node not found');
                }

                $node->appendTo($parent);
            } else {
                // Иначе создаём root
                $node->makeRoot();
            }
            $node->save(); // я добавил, кажется paulzi не сохраняет сам модели
            $transaction->commit();

            // Возвращаем патч для обновления дерева
            return [
                'success' => true,
                'node' => $this->getTreeDataSource()->modelToDto($node),
                'patch' => $this->generatePatchAfterCreate($node),
            ];
        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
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

        /** @var $modelClass Node */
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($id);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $data = Yii::$app->request->post();

        if (empty($data)) {
            throw new BadRequestHttpException('No data provided');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $this->updateNodeFromRequest($node, $data);
            $node->save(false);

            $transaction->commit();

            return [
                'success' => true,
                'node' => $this->getTreeDataSource()->modelToDto($node),
                'patch' => [
                    'updatedNodes' => [$this->getTreeDataSource()->modelToDto($node)],
                ],
            ];
        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Action: удалить узел
     *
     * @param int $id
     * @return array
     * @throws NotFoundHttpException
     * @throws Exception|Throwable
     */
    public function actionDelete(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        /** @var $modelClass Node */
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($id);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Собираем ID удаляемых узлов (включая потомков)
            $removedIds = $node->getDescendants()->select('id')->all();
            $removedIds[] = $node->id;

            $node->deleteWithChildren();

            $transaction->commit();

            return [
                'success' => true,
                'patch' => [
                    'removedNodeIds' => $removedIds,
                ],
            ];
        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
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

        if (!isset($data['nodeId'])) {
            throw new BadRequestHttpException('nodeId is required');
        }

        /** @var $modelClass Node */
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($data['nodeId']);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            // Сохраняем старое дерево до перемещения
            $oldTreeId = $node->tree;

            // Нормализуем пустые строки в null
            $targetParentId = !empty($data['targetParentId']) ? $data['targetParentId'] : null;
            $position = $data['position'] ?? 'inside';
            $referenceId = !empty($data['referenceId']) ? $data['referenceId'] : null;

            Yii::debug([
                'action' => 'move',
                'nodeId' => $data['nodeId'],
                'targetParentId' => $targetParentId,
                'position' => $position,
                'referenceId' => $referenceId,
                'oldTreeId' => $oldTreeId,
                'raw_data' => $data
            ], 'tree-widget');

            if ($position === 'inside') {
                // Перемещаем внутрь targetParent
                if ($targetParentId === null) {
                    // Делаем root
                    $node->makeRoot();
                } else {
                    $parent = $modelClass::findOne($targetParentId);
                    if (!$parent) {
                        throw new NotFoundHttpException("Target parent not found: $targetParentId");
                    }
                    $node->appendTo($parent);
                }
            } else {
                // Перемещаем before/after reference
                if ($referenceId === null) {
                    throw new BadRequestHttpException('referenceId is required for before/after position');
                }

                $reference = $modelClass::findOne($referenceId);
                if (!$reference) {
                    throw new NotFoundHttpException('Reference node not found');
                }

                if ($position === 'before') {
                    $node->insertBefore($reference);
                } else {
                    $node->insertAfter($reference);
                }
            }

            $node->save(); // я добавил, кажется paulzi не сохраняет сам модели
            $transaction->commit();

            // Обновляем модель из БД для получения актуальных значений после перемещения
            $node->refresh();

            // Генерируем патч со всеми затронутыми узлами
            $patch = $this->generatePatchAfterMove($node, $oldTreeId);

            return [
                'success' => true,
                'patch' => $patch,
            ];
        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Action: переключить статус узла
     *
     * @param int $id
     * @return array
     * @throws NotFoundHttpException|Exception
     */
    public function actionToggleStatus(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        /** @var $modelClass Node */
        $modelClass = $this->getTreeModelClass();
        $node = $modelClass::findOne($id);

        if (!$node) {
            throw new NotFoundHttpException('Node not found');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $node->status = $node->status ? 0 : 1;
            $node->save(false);
            $transaction->commit();
            return [
                'success' => true,
                'node' => $this->getTreeDataSource()->modelToDto($node),
                'patch' => [
                    'updatedNodes' => [$this->getTreeDataSource()->modelToDto($node)],
                ],
            ];
        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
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

            $html = $this->renderEditForm($node);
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

        $mode = Yii::$app->request->post('mode');

        if ($mode === 'create') {
            return $this->actionCreate();
        } elseif ($mode === 'edit') {
            $id = Yii::$app->request->post('id');
            if (!$id) {
                throw new BadRequestHttpException('id is required for edit mode');
            }
            return $this->actionUpdate((int)$id);
        } else {
            throw new BadRequestHttpException('Invalid mode');
        }
    }
}
