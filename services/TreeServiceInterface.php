<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager\services;

use Besnovatyj\NestedSets\NestedSetsRepository;
use Besnovatyj\TreeManager\Manager\entities\Node;
use Besnovatyj\TreeManager\Manager\forms\TreeNodeFormInterface;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Интерфейс сервиса управления деревом
 *
 * Определяет контракт для сервисов работы с Nested Sets деревьями.
 * Все операции CRUD должны проходить через сервис, а не напрямую через модели.
 */
interface TreeServiceInterface
{
    /**
     * Получить репозиторий NestedSets для чтения данных дерева
     *
     * @return NestedSetsRepository
     */
    public function getRepository(): NestedSetsRepository;

    /**
     * Создать узел из формы
     *
     * @param TreeNodeFormInterface $form Валидированная форма
     * @return Node Созданный узел
     * @throws DomainException Если валидация формы не прошла
     * @throws RuntimeException Если не удалось сохранить узел
     */
    public function createNode(TreeNodeFormInterface $form): Node;

    /**
     * Обновить узел из формы
     *
     * @param TreeNodeFormInterface $form Валидированная форма с ID узла
     * @return Node Обновленный узел
     * @throws DomainException Если валидация формы не прошла
     * @throws InvalidArgumentException Если не указан ID узла
     * @throws RuntimeException Если не удалось сохранить узел
     */
    public function updateNode(TreeNodeFormInterface $form): Node;

    /**
     * Удалить узел
     *
     * @param int $nodeId ID удаляемого узла
     * @param string $mode Режим удаления: 'subtree' (с потомками) или 'reparent' (потомков к родителю)
     * @return void
     * @throws DomainException Если узел не найден
     */
    public function deleteNode(int $nodeId, string $mode = 'subtree'): void;

    /**
     * Переместить узел в дереве
     *
     * @param int $nodeId ID перемещаемого узла
     * @param int|null $targetParentId ID целевого родителя (null для создания root)
     * @param string $position Позиция: 'inside', 'before', 'after'
     * @param int|null $referenceId ID узла-ориентира (для before/after)
     * @return Node Перемещенный узел
     * @throws DomainException Если узел не найден
     * @throws InvalidArgumentException Если referenceId не указан для before/after
     */
    public function moveNode(
        int $nodeId,
        ?int $targetParentId,
        string $position,
        ?int $referenceId = null
    ): Node;

    /**
     * Переключить статус узла (0 ↔ 1)
     *
     * @param int $nodeId ID узла
     * @return Node Узел с обновленным статусом
     * @throws DomainException Если узел не найден
     * @throws RuntimeException Если не удалось сохранить узел
     */
    public function toggleStatus(int $nodeId): Node;

    /**
     * Получить узел по ID
     *
     * @param int $nodeId ID узла
     * @return Node Найденный узел
     * @throws DomainException Если узел не найден
     */
    public function getNode(int $nodeId): Node;

    /**
     * Переместить корень перед другим корнем в порядке сортировки
     *
     * @param int $rootId ID перемещаемого корня
     * @param int $targetRootId ID целевого корня (root встанет перед ним)
     * @return void
     * @throws DomainException Если узлы не найдены или не являются корнями
     */
    public function moveRootBefore(int $rootId, int $targetRootId): void;

    /**
     * Переместить корень после другого корня в порядке сортировки
     *
     * @param int $rootId ID перемещаемого корня
     * @param int $targetRootId ID целевого корня (root встанет после него)
     * @return void
     * @throws DomainException Если узлы не найдены или не являются корнями
     */
    public function moveRootAfter(int $rootId, int $targetRootId): void;

    /**
     * Переместить корень на конкретную позицию (1-based)
     *
     * @param int $rootId ID перемещаемого корня
     * @param int $position Целевая позиция (1-based)
     * @return void
     * @throws DomainException Если узел не найден или не является корнем
     */
    public function moveRootToPosition(int $rootId, int $position): void;

    /**
     * Нормализовать sort_order всех корней (1, 2, 3, ...)
     *
     * @return void
     */
    public function reindexRoots(): void;
}
