<?php


/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

namespace Besnovatyj\TreeManager\Manager\entities;

use yii\db\ActiveRecord;

/**
 * @property int $id - Primary Key
 * @property int $tree - Номер дерева
 * @property int $lft - Левый ключ
 * @property int $rgt - Правый ключ
 * @property int $depth - Глубина
 * @property int $status - Статус активности пункта
 * @property string $slug - Уникальный идентификатор. У корней уникален. У листьев - $root->slug + '#' + $this->slug
 * @property int $sort_order - Порядок сортировки корневых узлов
 */
class Node extends ActiveRecord
{
    public function transactions(): array
    {
        return [
            self::SCENARIO_DEFAULT => self::OP_ALL,
        ];
    }

}
