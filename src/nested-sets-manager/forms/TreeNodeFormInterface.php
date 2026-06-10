<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

declare(strict_types=1);

namespace Besnovatyj\TreeManager\Manager\forms;

/**
 * Интерфейс формы узла дерева
 *
 * Определяет контракт для форм создания и редактирования узлов дерева.
 * Все формы для работы с TreeModule должны реализовывать этот интерфейс.
 */
interface TreeNodeFormInterface
{
    public int|string|null $nodeId {
        get;
    }

    public int|string|null $parentId {
        get;
    }

    public int|string $status {
        get;
    }

}
