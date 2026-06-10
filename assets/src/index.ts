/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

// assets/src/index.ts — entry виджета дерева для Yii2-фасада.
//
// Тонкая обёртка: вся логика живёт в @besnovatyj/tree-widget-core, здесь — только
// реэкспорт публичного API ядра (yii2-специфичных дефолтов пока нет). Импорт ядра
// выполняет его side effects: автоинициализацию контейнеров с [data-tree-config].
// Список экспортов — ровно тот, что был у прежнего src/widget (window.TreeWidget.*).

export {
    createTreeWidget,
    createYii2TreeWidget,
    autoInitAll,
    Yii2TreeBackend,
    FetchTransport,
    LocalStorageAdapter,
    SessionStorageAdapter,
    MemoryStorageAdapter
} from '@besnovatyj/tree-widget-core';
