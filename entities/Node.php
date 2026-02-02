<?php

namespace common\treeModule\entities;

use paulzi\nestedsets\NestedSetsBehavior;
use yii\db\ActiveRecord;

/**
 * @property int $id - Primary Key
 * @property int $tree - Номер дерева
 * @property int $lft - Левый ключ
 * @property int $rgt - Правый ключ
 * @property int $depth - Глубина
 * @property int $status - Статус активности пункта
 * @property string $slug - Уникальный идентификатор. У корней уникален. У листьев - $root->slug + '#' + $this->slug
 *
 * @mixin NestedSetsBehavior
 */
class Node extends ActiveRecord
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

}
