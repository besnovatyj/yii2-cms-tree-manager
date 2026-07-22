<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager\controllers;

use Besnovatyj\NestedSets\NestedSetsException;
use Besnovatyj\TreeManager\Manager\entities\Node;
use Besnovatyj\TreeManager\Manager\TreeDataSource;
use Besnovatyj\TreeManager\Manager\TreeManager;
use DomainException;
use Throwable;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;
use yii\web\UnprocessableEntityHttpException;

/**
 * TreeController — generic контроллер для управления Nested Sets деревом
 *
 * Конкретный класс (не трейт). Все зависимости через конструктор или public-свойства.
 * Заменяет TreeControllerTrait и per-module Controller классы.
 *
 * Модуль не создаёт свой контроллер — он регистрирует TreeController в controllerMap:
 *
 * ```php
 * // Module.php
 * public function init(): void
 * {
 *     parent::init();
 *     $this->controllerMap['category'] = [
 *         'class' => TreeController::class,
 *         'treeManager' => Instance::of('person.tree.manager'),
 *         'dataSource' => new TreeDataSource(Category::class, ...),
 *         'createFormClass' => CategoryForm::class,
 *         'updateFormClass' => CategoryForm::class,
 *         'formView' => '@Besnovatyj/Person/views/backend/category/_form',
 *         'indexTitle' => 'Управление категориями',
 *     ];
 * }
 * ```
 *
 * Если модулю нужны кастомные actions, он наследует TreeController.
 */
class TreeController extends Controller
{
    /** @var TreeManager Менеджер дерева */
    public TreeManager $treeManager;

    /** @var TreeDataSource Источник данных для виджета */
    public TreeDataSource $dataSource;

    /** @var string Класс формы создания узла */
    public string $createFormClass;

    /** @var string Класс формы редактирования узла */
    public string $updateFormClass;

    /** @var string Путь к view-файлу формы (_form.php) */
    public string $formView;

    /** @var string Заголовок страницы index */
    public string $indexTitle = '';

    /**
     * @var callable|null Серверная проверка прав: function(string $operation, ?Node $node): bool
     *
     * ВАЖНО: `permissions` в конфиге TreeWidget — только UX-подсказка (прячет кнопки в UI),
     * настоящий enforcement — здесь. Операции: create, edit, delete, move, toggleStatus.
     * null — все операции разрешены (обратная совместимость; доступ к контроллеру в целом
     * по-прежнему ограничивается behaviors()/RBAC модуля-потребителя).
     */
    public $checkAccess = null;

    // =========================================================================
    // Actions
    // =========================================================================

    /**
     * Страница управления деревом
     */
    public function actionIndex(): string
    {
        return $this->render('index', [
            'title' => $this->indexTitle,
            'treeDataSource' => $this->dataSource,
        ]);
    }

    /**
     * Создать узел
     *
     * @return array
     * @throws BadRequestHttpException|ForbiddenHttpException|UnprocessableEntityHttpException|ServerErrorHttpException
     */
    public function actionCreate(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $data = Yii::$app->request->post();

        if (empty($data)) {
            throw new BadRequestHttpException('No data provided');
        }

        $this->ensureCan('create');

        $parentId = $data['parentId'] ?? null;
        $form = new $this->createFormClass(null, (int)$parentId);

        if (!$form->load($data) || !$form->validate()) {
            return [
                'success' => false,
                'errors' => $form->getErrors(),
                'message' => 'Validation failed',
            ];
        }

        return $this->execute(function () use ($form): array {
            $node = $this->treeManager->createNode($form);

            return [
                'success' => true,
                'node' => $this->dataSource->modelToDto($node),
                'patch' => $this->generatePatchAfterCreate($node),
            ];
        });
    }

    /**
     * Обновить узел
     *
     * @param int $id ID узла
     * @return array
     * @throws BadRequestHttpException|ForbiddenHttpException|UnprocessableEntityHttpException|ServerErrorHttpException
     */
    public function actionUpdate(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $data = Yii::$app->request->post();

        if (empty($data)) {
            throw new BadRequestHttpException('No data provided');
        }

        return $this->execute(function () use ($id, $data): array {
            $node = $this->treeManager->getNode($id);
            $this->ensureCan('edit', $node);
            $form = new $this->updateFormClass($node);

            if (!$form->load($data) || !$form->validate()) {
                return [
                    'success' => false,
                    'errors' => $form->getErrors(),
                    'message' => 'Validation failed',
                ];
            }

            $node = $this->treeManager->updateNode($form);

            return [
                'success' => true,
                'node' => $this->dataSource->modelToDto($node),
                'patch' => [
                    'updatedNodes' => [$this->dataSource->modelToDto($node)],
                ],
            ];
        });
    }

    /**
     * Удалить узел
     *
     * @param int $id ID узла
     * @return array
     * @throws ForbiddenHttpException|UnprocessableEntityHttpException|ServerErrorHttpException
     */
    public function actionDelete(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return $this->execute(function () use ($id): array {
            $repo = $this->treeManager->getRepository();
            $node = $this->treeManager->getNode($id);
            $this->ensureCan('delete', $node);

            $mode = Yii::$app->request->post('mode', 'subtree');

            if ($mode === 'reparent') {
                $removedIds = [$node->id];

                $this->treeManager->deleteNode($id, 'reparent');

                // Загружаем обновлённые узлы дерева
                $modelClass = $this->treeManager->getModelClass();
                $updatedNodes = $modelClass::find()
                    ->andWhere(['tree' => $node->tree])
                    ->orderBy(['lft' => SORT_ASC])
                    ->all();

                return [
                    'success' => true,
                    'patch' => [
                        'removedNodeIds' => $removedIds,
                        'updatedNodes' => array_map(
                            [$this->dataSource, 'modelToDto'],
                            $updatedNodes
                        ),
                    ],
                ];
            }

            // Режим subtree: собираем ID удаляемых узлов (включая потомков)
            $descendants = $repo->findDescendants($node, null, true);
            $removedIds = array_map(fn($n) => $n->id, $descendants);

            $this->treeManager->deleteNode($id, 'subtree');

            return [
                'success' => true,
                'patch' => [
                    'removedNodeIds' => $removedIds,
                ],
            ];
        });
    }

    /**
     * Переместить узел
     *
     * @return array
     * @throws BadRequestHttpException|ForbiddenHttpException|UnprocessableEntityHttpException|ServerErrorHttpException
     */
    public function actionMove(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $data = Yii::$app->request->post();

        $nodeId = $data['id'] ?? $data['nodeId'] ?? null;
        if (!$nodeId) {
            throw new BadRequestHttpException('nodeId is required');
        }

        $nodeId = (int)$nodeId;

        return $this->execute(function () use ($nodeId, $data): array {
            $repo = $this->treeManager->getRepository();
            $node = $this->treeManager->getNode($nodeId);
            $this->ensureCan('move', $node);

            // Сохраняем старое дерево до перемещения
            $oldTreeId = $node->tree;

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
                'raw_data' => $data,
            ], 'tree-widget');

            $node = $this->treeManager->moveNode($nodeId, $targetParentId, $position, $referenceId);

            $patch = $isRootSort
                ? $this->generatePatchAfterRootSort()
                : $this->generatePatchAfterMove($node, $oldTreeId);

            return [
                'success' => true,
                'patch' => $patch,
            ];
        });
    }

    /**
     * Переключить статус узла
     *
     * @param int $id ID узла
     * @return array
     * @throws ForbiddenHttpException|UnprocessableEntityHttpException|ServerErrorHttpException
     */
    public function actionToggleStatus(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return $this->execute(function () use ($id): array {
            $this->ensureCan('toggleStatus', $this->treeManager->getNode($id));

            $node = $this->treeManager->toggleStatus($id);

            return [
                'success' => true,
                'node' => $this->dataSource->modelToDto($node),
                'patch' => [
                    'updatedNodes' => [$this->dataSource->modelToDto($node)],
                ],
            ];
        });
    }

    /**
     * Проверить целостность дерева
     *
     * @return array
     */
    public function actionCheckIntegrity(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return $this->execute(function (): array {
            // Полная проверка из PHP-ядра (корни, lft<rgt, уникальность, непрерывность,
            // depth против родителя, счётчик узлов) — вместо прежнего поиска
            // только дубликатов lft/rgt; перенесена из legacy MenuRepository.
            $errors = $this->treeManager->checkIntegrity();

            if ($errors !== []) {
                return [
                    'success' => false,
                    'errors' => $errors,
                ];
            }

            return [
                'success' => true,
                'message' => 'Tree integrity is OK',
            ];
        });
    }

    /**
     * Загрузить дочерние узлы (lazy loading)
     *
     * @param int $id ID родительского узла
     * @return array
     */
    public function actionLoadChildren(int $id): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $children = $this->dataSource->loadChildren($id);

        return [
            'success' => true,
            'children' => $children,
        ];
    }

    /**
     * Получить HTML формы для создания/редактирования
     *
     * @return array
     * @throws NotFoundHttpException|BadRequestHttpException|ForbiddenHttpException|UnprocessableEntityHttpException|ServerErrorHttpException
     */
    public function actionGetForm(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $mode = Yii::$app->request->get('mode');
        $nodeId = Yii::$app->request->get('nodeId');
        $parentId = Yii::$app->request->get('parentId');

        return $this->execute(function () use ($mode, $nodeId, $parentId): array {
            if ($mode === 'create') {
                $this->ensureCan('create');
                $form = new $this->createFormClass(null, $parentId !== '' ? (int)$parentId : null);
                $html = $this->renderAjax($this->formView, ['model' => $form]);
                $title = 'Create Node';
            } elseif ($mode === 'edit') {
                if (!$nodeId) {
                    throw new BadRequestHttpException('nodeId is required for edit mode');
                }

                $node = $this->treeManager->getNode((int)$nodeId);
                $this->ensureCan('edit', $node);
                $form = new $this->updateFormClass($node, $parentId !== '' ? (int)$parentId : null);
                $html = $this->renderAjax($this->formView, ['model' => $form]);
                $title = 'Edit Node';
            } else {
                throw new BadRequestHttpException('Invalid mode');
            }

            return [
                'html' => $html,
                'title' => $title,
            ];
        });
    }

    // =========================================================================
    // Обработка ошибок и права
    // =========================================================================

    /**
     * Выполнить операцию с маппингом ошибок (образец — FileManagerController::execute()):
     *  - {@see HttpException} — пробрасываем как есть (403/404/400 и т.п.);
     *  - доменные ({@see NestedSetsException}, {@see DomainException}) — сообщение
     *    пригодно для пользователя → 422 с этим сообщением;
     *  - прочие {@see Throwable} — внутренняя ошибка (БД, инфраструктура):
     *    детали ТОЛЬКО в лог, наружу — нейтральный текст без подробностей → 500.
     *
     * @param callable():array $operation
     * @return array
     * @throws UnprocessableEntityHttpException|ServerErrorHttpException|HttpException
     */
    protected function execute(callable $operation): array
    {
        try {
            return $operation();
        } catch (HttpException $e) {
            throw $e;
        } catch (NestedSetsException | DomainException $e) {
            Yii::warning($e->getMessage(), __METHOD__);
            throw new UnprocessableEntityHttpException($e->getMessage(), 0, $e);
        } catch (Throwable $e) {
            Yii::$app->errorHandler->logException($e);
            throw new ServerErrorHttpException('Внутренняя ошибка операции с деревом.', 0, $e);
        }
    }

    /**
     * Проверить право на операцию ({@see $checkAccess})
     *
     * @throws ForbiddenHttpException Если операция запрещена
     */
    protected function ensureCan(string $operation, ?Node $node = null): void
    {
        if ($this->checkAccess !== null && !call_user_func($this->checkAccess, $operation, $node)) {
            throw new ForbiddenHttpException("Операция '{$operation}' запрещена");
        }
    }

    // =========================================================================
    // Генерация патчей для обновления виджета
    // =========================================================================

    /**
     * Патч после создания узла
     *
     * @param Node $node Созданный узел
     * @return array
     */
    protected function generatePatchAfterCreate(Node $node): array
    {
        $modelClass = $this->treeManager->getModelClass();

        $affectedNodes = $modelClass::find()
            ->andWhere(['tree' => $node->tree])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        return [
            'updatedNodes' => array_map(
                [$this->dataSource, 'modelToDto'],
                $affectedNodes
            ),
        ];
    }

    /**
     * Патч после перемещения узла
     *
     * @param Node $node Узел после перемещения
     * @param int|null $oldTreeId ID дерева до перемещения (null в одно-древовидном режиме, когда tree не заполняется)
     * @return array
     */
    protected function generatePatchAfterMove(Node $node, ?int $oldTreeId): array
    {
        $modelClass = $this->treeManager->getModelClass();

        $affectedNodes = $modelClass::find()
            ->andWhere(['tree' => $node->tree])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        // Если узел переместился между деревьями, добавляем узлы из старого
        if ($oldTreeId !== $node->tree) {
            $oldTreeNodes = $modelClass::find()
                ->andWhere(['tree' => $oldTreeId])
                ->orderBy(['lft' => SORT_ASC])
                ->all();

            $affectedNodes = array_merge($affectedNodes, $oldTreeNodes);
        }

        return [
            'updatedNodes' => array_map(
                [$this->dataSource, 'modelToDto'],
                $affectedNodes
            ),
        ];
    }

    /**
     * Патч после сортировки корней
     *
     * @return array
     */
    protected function generatePatchAfterRootSort(): array
    {
        $modelClass = $this->treeManager->getModelClass();

        $roots = $modelClass::find()
            ->andWhere(['depth' => 0])
            ->orderBy(['sort_order' => SORT_ASC])
            ->all();

        return [
            'updatedNodes' => array_map(
                [$this->dataSource, 'modelToDto'],
                $roots
            ),
        ];
    }
}
