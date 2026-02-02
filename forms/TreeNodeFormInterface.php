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
    /**
     * Получить ID узла (null для создания, int для редактирования)
     *
     * @return int|null
     */
    public function getNodeId(): ?int;

    /**
     * Получить ID родительского узла
     *
     * @return int|null
     */
    public function getParentId(): ?int;

    /**
     * Получить статус узла
     *
     * @return int
     */
    public function getStatus(): int;

    /**
     * Получить Model для валидации
     *
     * @return Model
     */
    public function getModel(): Model;

    /**
     * Загрузить данные в форму
     *
     * @param array $data Данные для загрузки
     * @param string|null $formName Имя формы
     * @return bool
     */
    public function load($data, $formName = null): bool;

    /**
     * Валидировать форму
     *
     * @param array|null $attributeNames Список атрибутов для валидации
     * @param bool $clearErrors Очистить предыдущие ошибки
     * @return bool
     */
    public function validate($attributeNames = null, $clearErrors = true): bool;

    /**
     * Получить ошибки валидации
     *
     * @param string|null $attribute Имя атрибута или null для всех
     * @return array
     */
    public function getErrors($attribute = null);

    /**
     * Получить все данные формы как массив
     *
     * @return array
     */
    public function toArray(): array;
}
