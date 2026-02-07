<?php

declare(strict_types=1);

namespace common\treeModule\forms;

use yii\base\Model;

/**
 * Базовая форма узла дерева (минимальная реализация)
 *
 * Используется как дефолтная форма если не указана конкретная.
 * Предоставляет минимальный набор полей для работы с деревом.
 */
class BaseTreeNodeForm extends Model implements TreeNodeFormInterface
{
    public ?int $nodeId = null;
    public ?int $parentId = null;
    public string $title = '';
    public int $status = 1;

    /**
     * @inheritdoc
     */
    public function rules(): array
    {
        return [
            [['title'], 'required'],
            [['nodeId', 'parentId', 'status'], 'integer'],
            [['title'], 'string', 'max' => 255],
            [['status'], 'in', 'range' => [0, 1]],
        ];
    }

    /**
     * @inheritdoc
     */
    public function attributeLabels(): array
    {
        return [
            'nodeId' => 'Node ID',
            'parentId' => 'Parent ID',
            'title' => 'Title',
            'status' => 'Status',
        ];
    }

    /** @inheritdoc */
    public function getNodeId(): ?int { return $this->nodeId; }
    /** @inheritdoc */
    public function getParentId(): ?int { return $this->parentId; }
    /** @inheritdoc */
    public function getStatus(): int { return $this->status; }
    /** @inheritdoc */
    public function getModel(): Model { return $this; }

    /**
     * @param array $fields
     * @param array $expand
     * @param true $recursive
     * @inheritdoc
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        return [
            'nodeId' => $this->nodeId,
            'parentId' => $this->parentId,
            'title' => $this->title,
            'status' => $this->status,
        ];
    }
}
