<?php

declare(strict_types=1);

namespace common\treeModule\forms;

use yii\base\Model;

/**
 * Интерфейс формы узла дерева
 *
 * Определяет контракт для форм создания и редактирования узлов дерева.
 * Все формы для работы с TreeModule должны реализовывать этот интерфейс.
 */
interface TreeNodeFormInterface
{
    public int|null $nodeId {
        get;
    }

    public int|null $parentId {
        get;
    }

    public int $status {
        get;
    }

    /**
     * Получить Model для валидации
     * @return Model
     */
    public function getModel(): Model;


}
