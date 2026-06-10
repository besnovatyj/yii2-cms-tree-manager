# Tree Manager: план разделения на пакеты

## Исходная заметка (besnovatyj)

Разделить на отдельные модули.
Переименовать nested sets "tree manager" в "nested sets", так как может захотеться использовать и другие подходы.
Виджет выделить в отдельный пакет, его можно использовать с любым бэкэндом.

---

## План (Claude, 2026-06-10) — по образцу разделения файлового менеджера

Аналогия с ФМ прямая: TS-ядро виджета + тонкая PHP-обвязка + PHP-бэкенд. Уроки ФМ-разделения
(зафиксированы в `yii2-cms-file/claude_2026.06.09.md`): (1) сначала МЕХАНИЧЕСКОЕ выделение,
рефакторинг — отдельными шагами после; (2) TS-first: `ports.ts`/`dto.ts` — источник истины,
бэкенд подстраивается; (3) release engineering (types/prepublishOnly/tsc-alias) — сразу,
а не «потом»; (4) «один шаг — один коммит».

### Текущее состояние (срез 2026-06-10)

- `src/widget/` — TS-виджет, уже FSD, уже есть чистый порт `ITreeDataSource`
  (`shared/api/tree/ports.ts`) и отчёт-паттерн `TreePatch` (лучше, чем было у ФМ на старте).
  `yii2Backend.ts` — по сути generic HTTP-реализация порта (endpoints настраиваемые),
  от Yii2 в ней только имя.
- `src/nested-sets-core/claude/` — PHP-ядро Nested Sets (Service/Repository/ColumnMap/Exception),
  namespace `Besnovatyj\TreeManager\Core\claude`.
- `src/nested-sets-core/old/` — legacy (MenuRepository/MenuService) — кандидат на удаление
  (решает besnovatyj).
- `src/nested-sets-manager/` — фасад: `TreeManager`, `TreeDataSource`, `TreeQueryScope`,
  PHP `TreeWidget`, `TreeController` (8 экшенов), `Node`, интерфейсы, `TreeAsset`.
- **Потребители**: 10 пакетов (actors, blog, catalog, documents, gallery, menu, page,
  performance, person, shop) — импортируют ТОЛЬКО `Besnovatyj\TreeManager\Manager\*`.
  `Core\*` напрямую не использует никто → ядро можно переименовывать/выносить,
  потребителей не трогая.

### Целевая карта пакетов

| Пакет | Где | Роль | Зависит от |
|---|---|---|---|
| `@besnovatyj/tree-widget-core` | `app/packages/npm/tree-widget-core` | npm-only TS-ядро виджета (FSD), framework-agnostic; `ITreeDataSource` + HTTP-реализация | — |
| `besnovatyj/yii2-nested-sets` | `app/packages/besnovatyj/yii2-nested-sets` | PHP-ядро Nested Sets (бывший `Core\claude`), namespace `Besnovatyj\NestedSets` | yii2 |
| `besnovatyj/yii2-cms-tree-manager` | (этот пакет; имя и namespace НЕ меняются) | фасад: TreeManager/TreeDataSource/TreeWidget/TreeController + AssetBundle с закоммиченным dist (бандлит npm-ядро — схема `yii2-cms-file-manager` ↔ `filemanager-core`) | оба выше |

Принципы (из исходной заметки):
- «nested sets» → отдельный пакет: tree-manager — фасад работы с деревом, NS — одна из
  реализаций. Абстракция «других подходов» (materialized path и т.п.) — НЕ сейчас: сначала
  механическое выделение; интерфейс реализации дерева — отдельный рефакторинг (фаза 6).
- Виджет — npm-пакет, цепляется к любому бэкенду через `ITreeDataSource` (уже так);
  Yii2 в ядре не упоминать: `yii2Backend.ts` → `httpDataSource.ts`, старое имя —
  deprecated-реэкспорт.
- Сегмент namespace `claude` при выносе PHP-ядра убрать: `Besnovatyj\NestedSets\{...}`.

### Фазы («один шаг — один коммит»)

**Фаза 0 — фиксация поведения.** ✅ 2026-06-10 — чеклист создан: `docs/ACCEPTANCE-CHECKLIST.md`
(menu / catalog / actors, все 9 экшенов; прогоны отмечаются в журнале внутри чеклиста).
Чеклист ручной проверки по 2–3 потребителям разного типа
(menu — корни с sort_order; catalog/category — глубокое дерево; actors/taxonomy): CRUD узла,
move (before/after/inside, межкорневое), toggle-status, lazy loadChildren, integrity-check,
персистентность expand-состояния. Это критерий приёмки всех следующих фаз.

**Фаза 1 — npm-ядро (механически).** ✅ 2026-06-10 — выполнена: пакет собран, dist закоммичен,
`@besnovatyj/tree-widget-core` ОПУБЛИКОВАН в npm. Детали:
- ✅ `src/widget/` скопирован в `app/packages/npm/tree-widget-core` ВМЕСТЕ с git-историей
  (`.git` переехал туда; страховка `src/widget/` осталась без `.git` — инертна, файлы нетронуты).
- ✅ Попутно: в репо виджета были незакоммиченные CRLF-правки (Windows/drvfs, 9 файлов,
  контентных изменений ноль — проверено `--ignore-cr-at-eol`) — нормализованы в LF,
  добавлен `.gitattributes` (`text=auto eol=lf`). Коммит `cbe0ac0`.
- ✅ package.json: имя `@besnovatyj/tree-widget-core`, files/exports/engines, `types`-скрипт
  (tsc emitDeclarationOnly + tsc-alias), `prepublishOnly`, esbuild `^0.28`, ts `^5.9.3`. Коммит `2557697`.
- ✅ `yii2Backend.ts` → `httpDataSource.ts` (`HttpTreeDataSource`/`HttpDataSourceConfig`),
  старые имена — deprecated-реэкспорты, публичный API не менялся. Коммит `ac96fdf`.
- ✅ Прогон type-check вскрыл 46 ДОНАСЛЕДОВАННЫХ ошибок (tsc никогда не гонялся начисто,
  esbuild типы не проверяет; ошибки блокировали эмиссию `.d.ts`). Исправлены без изменения
  runtime: события → карта payload'ов; `deleteNode` mode `'node-only'|'with-children'` в
  ports/httpDataSource был неверен — сервер ждёт `'subtree'|'reparent'` (типы выровнены по
  серверу); точечные `| undefined` под `exactOptionalPropertyTypes`. Коммит `a71284c`.
- ✅ besnovatyj: собрано, `.d.ts` проверены, dist закоммичен, пакет опубликован в npm.

`src/widget/` → `app/packages/npm/tree-widget-core`
(соглашение: npm-only пакеты — в `packages/npm/`). package.json: имя
`@besnovatyj/tree-widget-core` (без yii2-префикса — ядро agnostic), `files: [dist, src]`,
`exports` (`.` + `./styles`), `prepublishOnly = build + types`. Проверить эмиссию `.d.ts`:
в tsconfig есть алиасы (`@shared/...`) — сразу заложить `tsc-alias` (урок ФМ: непереносимые
алиасы в публичных declarations). Поднять esbuild `^0.20` → `^0.28` (уровень остальных
пакетов). Git-репо, собрать dist, закоммитить.

**Фаза 2 — composer-фасад потребляет ядро.** ✅ 2026-06-10 — выполнена (ядро v1.1.0
опубликовано, фасад собран, чеклист фазы 0 зелёный):
- ✅ Ядру добавлена ESM-цель (`dist/index.esm.js`, v1.1.0, коммит `a4e81e1` в tree-widget-core) —
  IIFE-dist ядра бандлить нельзя (экспорты теряются); пункт «две цели esbuild» из фазы 5
  частично сделан досрочно.
- ✅ В корне tree-manager: `package.json` (`@besnovatyj/yii2-cms-tree-manager-build`, private,
  deps `~1.1.0`), `esbuild.js` (IIFE `TreeWidget` + CSS → `assets/dist/`, настройки 1:1 со старой
  сборкой), `assets/src/index.ts` (реэкспорт ровно прежнего публичного API ядра),
  `assets/src/styles.css` (`@import` стилей ядра), `tsconfig.json`.
- ✅ `TreeAsset::$sourcePath` → `__DIR__ . '/../../../assets/dist'` (алиас `@Besnovatyj/TreeManager`
  покрывает только `src/`, поэтому `__DIR__`, как у FileManagerCoreAsset).
- ⚠️ До первой сборки `assets/dist/` НЕ существует — виджет в админке сломан, собрать сразу же.
- ✅ besnovatyj: ядро v1.1.0 опубликовано, фасад собран, чеклист пройден (cutover состоялся).
- `src/widget/` оставлен как страховка (без `.git` и без composer.json — инертен).

План фазы был: В tree-manager тонкий entry
(`assets/src/index.ts`: реэкспорт ядра + yii2-специфичные дефолты, если будут), esbuild
бандлит `@besnovatyj/tree-widget-core` внутрь `assets/dist/`, dist коммитится.
`TreeAsset.sourcePath` → новый dist. `src/widget/` пока НЕ удалять (страховка, cutover —
фаза 7). ВАЖНО (урок `yii2-cms-file-before`): страховку держать БЕЗ composer.json с боевым
именем пакета (wildcard path-репо `./packages/besnovatyj/*` найдёт дубликат) и помнить, что
лишняя директория в `packages/besnovatyj/` уже триггерила drvfs-баг усечения readdir.

**Фаза 3 — PHP-ядро Nested Sets.** ✅ 2026-06-10 — выполнена (composer update прогнан, чеклист зелёный):
- ✅ Пакет `app/packages/besnovatyj/yii2-nested-sets` создан: 4 класса как есть,
  namespace `Besnovatyj\NestedSets`, свой git (коммит `2389538`), README-заглушка (полный — фаза 5).
- ✅ tree-manager: импорты обновлены (TreeManager, TreeQueryScope, TreeServiceInterface);
  composer.json: `require besnovatyj/yii2-nested-sets ^1.0`, psr-4 оставлен ТОЛЬКО
  `Manager\ → src/nested-sets-manager/` (базовый и Core-маппинги удалены — классов под ними нет,
  алиас `@Besnovatyj/TreeManager` живьём нигде не использовался), email-placeholder заменён.
- ⚠️ Отклонения от плана фазы: (1) `version: 1.0.0` в новом пакете ОСТАВЛЕН — конвенция всех
  соседей под path-репо `./packages/besnovatyj/*` при `minimum-stability: stable`; (2) план
  утверждал «Core\* напрямую не использует никто» — неверно: `yii2-cms-person/ImportService`
  импортировал `Core\claude\*`; обновлён + зависимость объявлена в его composer.json
  (коммит `5f0f879` в person). Гигиена на потом: person использует и `Manager\*`,
  но tree-manager в его require так и не объявлен.
- ✅ Sweep: `TreeManager\Core` вне страховки (`src/nested-sets-core/`, `src/widget/`) не остался.
- ✅ Обнаружен вложенный git-репо `src/nested-sets-manager/.git` (история PHP-фасада) —
  правки фаз 2–3 по фасаду закоммичены в него: `cc96e9e` (TreeAsset → assets/dist),
  `0fc2837` (импорты → Besnovatyj\NestedSets).
- ✅ besnovatyj: composer update прогнан, чеклист зелёный.
- `src/nested-sets-core/` (claude/ + old/) оставлен как страховка до фазы 7.

План фазы был: `src/nested-sets-core/claude/` → новый пакет
`besnovatyj/yii2-nested-sets`, namespace `Besnovatyj\NestedSets` (4 класса). В tree-manager
обновить импорты (их трогают только TreeManager/TreeDataSource). Потребители не меняются.
`composer.json` tree-manager: `require: besnovatyj/yii2-nested-sets`; убрать избыточные
psr-4 маппинги (`Besnovatyj\TreeManager\` → `src/` уже покрывает Core/Manager), placeholder
email и захардкоженный `version` (новым пакетам — сразу без этих огрехов).

**Фаза 4 — TS-first ревизия контрактов.** 🔄 2026-06-10 — код готов, ждёт сборки/прогона:
- ✅ (е) Дубль контрактов слит: `ITreeDataSource` (ports.ts) — единственный источник истины,
  `TreeDataSource` — deprecated-алиас; `checkIntegrity` обязателен. Коммит `c23fc6a` (ядро).
- ✅ (д) Сериализация: `undefined`/`null` больше не отправляются строками (`String(undefined)`
  давал `referenceId="undefined"`). Коммит `e295700` (ядро).
- ✅ (б) Ошибки валидации доезжают до UI: `applyFieldErrors` (shared/lib) матчит и Yii2-имена
  `FormName[attr]` (старый селектор `[name="attr"]` не находил НИКОГДА); несматченные — Toast.
  Коммит `d3d2f29` (ядро).
- ✅ (а) Прокидывание ошибок: ядро — `HttpError` (message из JSON-тела) + `TreeDataSourceError`
  (`ensureOk`: HTTP 200 + success:false больше НЕ применяется как пустой «успех»), catch-блоки
  фич показывают серверное сообщение, drag-drop сбой теперь виден (был только console.error) —
  коммит `a98ab95` (ядро); PHP — `TreeController::execute()` по образцу ФМ: домен → 422,
  прочее → лог + нейтральный 500 (раньше: 200 + сырой `$e->getMessage()` наружу) —
  коммит `7273132` (репо фасада).
- ✅ (в) Серверный enforcement прав: `TreeController::$checkAccess` (callable) +
  `ensureCan()` во всех мутирующих экшенах и get-form; `TreeWidget::$permissions`
  задокументирован как UX-подсказка. Тот же коммит `7273132`. По умолчанию null (BC),
  потребители подключают по мере надобности.
- ✅ (г) `getConfig()` не плодим — конфиг по-прежнему через PHP-виджет.
- ✅ Ядро v1.2.0 (коммит `0277be3`), зависимость фасада поднята до `~1.2.0`.
- ⬜ besnovatyj: `php -l` по TreeController; опубликовать ядро v1.2.0; в фасаде
  `npm update @besnovatyj/tree-widget-core && npm run build`; прогнать чеклист фазы 0 +
  дополнительно: невалидная форма (ошибки видны у полей), перенос узла в собственного
  потомка (Toast с доменным сообщением, дерево не рассинхронизировано).

Исходный план фазы (по образцу §5 ФМ-анализа). `TreePatch` уже
отчёт-паттерн — сохранить и развить. Проверить/привести: (а) error mapping бэкенда —
доменные ошибки 422 с сообщением, прочее нейтральный 500, детали в лог (готовый образец —
`FileManagerController::execute()` + `parsePath`/`serviceFor`); (б) ошибки валидации
серверных форм ДОЛЖНЫ доезжать до UI (пункт 1 из `src/widget/!!!TODO.MD`); (в) `permissions`
виджета — семантика «UX-подсказка, enforcement на сервере» (проверить, что TreeController
реально проверяет права, а не доверяет виджету); (г) аналог `getConfig()` НЕ плодить —
конфиг приходит через PHP-виджет, виджет не standalone-SPA (отличие от ФМ);
(д) найдено при фиксации типов (2026-06-10): `httpDataSource.createNode/updateNode`
сериализуют `undefined` как строку `"undefined"` (`String(value)` по `Object.entries`) —
сервер может получать `referenceId="undefined"`; починить сериализацию (пропускать undefined)
и проверить, как PHP это сейчас переживает; (е) слить дубль контрактов `TreeDataSource`
(shared/config/types.ts) и `ITreeDataSource` (shared/api/tree/ports.ts) в один.

**Фаза 5 — release engineering.** ✅ 2026-06-10 — выполнена:
- ✅ README трёх пакетов: ядро — переписан (имя, IIFE/ESM-подключение, таблица контракта
  порт↔endpoints↔экшены, контракт ошибок, порядок сборки; коммит `30e85fc`); yii2-nested-sets —
  полный (API, транзакционность, контракты); фасад — новый корневой README.md (+ схема во
  внутреннем README актуализирована, коммит `4f7d879` репо фасада).
- ✅ Хвосты `!!!TODO.MD` ядра закрыты все 4: ошибки (фаза 4), ES6+IIFE (фаза 2),
  сортировка корней (была), example.html переведён на ESM-бандл (IIFE никогда и не был
  импортируемым модулем) + README (коммит `30e85fc`).
- ✅ Лицензии/авторы выровнены: LICENSE ядра был «Yii2-CMS Project» → Besnovatyj (`65a5ed7`).
- ✅ Теги: tree-widget-core `v1.2.1` (код) и `v1.2.2` (док-релиз), yii2-nested-sets `v1.0.0`.
  Вложенный репо фасада не тегируем — он временный (см. фазу 7).
- ⬜ besnovatyj: `npm pack --dry-run` в ядре (визуальная проверка состава тарбола),
  `npm publish` v1.2.2 (только доки/LICENSE, код не менялся — фасад пересобирать не нужно).

Исходный план фазы: README всех трёх пакетов (порядок сборки, контракт
виджет↔бэкенд, endpoints), `npm pack --dry-run`, выравнивание лицензий/авторов, теги v1.0.0.
Хвосты из `src/widget/!!!TODO.MD`: ES6+IIFE форматы подключения (две цели esbuild),
обновить `example.html` и README в самом конце.

**Фаза 6 (отложено, после стабилизации) — абстракция «других подходов».** Интерфейс
реализации дерева в фасаде (NS — первая реализация). Делать только при появлении реальной
второй реализации — не проектировать заранее (урок ФМ: расширяемость закладывается
optional-полями контракта, а не спекулятивными слоями).

### Ревизия старых .md (2026-06-10, перед фазой 7)

Проверены все 8 файлов в `src/nested-sets-manager` и `src/widget`. Итог:

**Закрыто/учтено:** `!!!Важное!!!.md` п.1 (вынос universal в Core — фаза 3);
`src/widget/!!!TODO.MD` — все 4 пункта (фазы 2/4/5); шапка `docs/oldest/todo.md` —
контроллер на формах ✓, `getRawBody`→`getPost` ✓, «не удалять старые сервис/репозиторий» →
лежат в `src/nested-sets-core/old/` (решение в фазе 7), «инструкция подключения» → README
фазы 5, «полное обновление дерева» → superseded паттерном TreePatch;
`docs/oldest/todo_new_ai.md` — исходное ТЗ, реализовано, остаётся историей в docs/oldest.

**НЕ учтено — требует решения besnovatyj:**
1. `!!!Важное!!!.md` п.2 «Убираю возможность работы без серверных форм» — разобрано детально
   (2026-06-10): конфигурируемый клиентский генератор форм УЖЕ удалён из TS-ядра (конфиг
   `forms` ядром не потребляется вообще); edit без serverForms уже невозможен (Toast
   «Edit form not configured»). Осталось три хвоста: (а) `createInline` — примитивный
   fallback-модал с одним полем title (`status: 'active'` хардкодом), работает и серверно
   валидируется (формы намеренно `formName(): ''`); (б) МЁРТВЫЙ конфиг: PHP
   `TreeWidget::$forms` пробрасывается в JS (`$config['forms']`) и игнорируется ядром +
   закомментированные `'forms' => [...]` в views menu/actors; (в) inline-rename (dblclick)
   живёт всегда — это НЕ форма, а UX-переименование (optimistic+rollback), трогать не надо.
   Безопасность ОК во всех путях: валидация всегда серверная (формы в actionCreate/Update),
   checkAccess/error mapping фазы 4 действуют. Решение besnovatyj: вариант А.
   ✅ 2026-06-10 выполнено: createInline удалён из ядра (v1.3.0, коммит `cf4e141`; create
   без serverForms → Toast, как edit); `TreeWidget::$forms` вычищен (коммит `679992d` репо
   фасада); 'forms'-блоки удалены из views 9 модулей (у page блок был АКТИВНЫМ — после
   удаления свойства дал бы UnknownPropertyException!), осиротевшие use-импорты форм тоже;
   коммиты во всех репо, КРОМЕ yii2-cms-documents — у него в git только LICENSE+composer.json
   («init»), весь src/ untracked: правка на диске, коммит за besnovatyj. Заметка в
   !!!Важное!!!.md помечена выполненной.
2. `docs/FullDoc.md` (живой, в npm-пакете) — устарел: имя пакета `@yii2-cms/tree-widget`
   в ~15 местах (Installation/импорты/ссылка на npm), не отражены переименования фазы 4.
   Минимум — шапка «частично устарел, актуальное в README»; максимум — вычитка.
3. `docs/SUPPLEMENTARY.md` §4 «Два интерфейса DataSource» — расхождение СЛИТО фазой 4
   (раздел описывает прошлое); §5 «Yii2TreeBackend» — переименован в HttpTreeDataSource;
   режимы `node-only`/`with-children` — никогда не были серверной правдой. Актуализировать.
4. Идеи из `docs/oldest/todo.md`, осознанно заменённые альтернативами, но потенциально
   ценные: «Переместить в...» (диалог выбора родителя; вместо него сделан Cut/Paste),
   Indent/Outdent, Drill-down, optimistic UI для move (для title/status уже есть).
   Зафиксированы здесь, чтобы не потерялись при удалении страховки.
5. Внутренний README фасада: не описан `checkAccess` (фаза 4; в корневом README есть);
   в API Reference уточнить, что `NestedSetsColumnMap` теперь из `Besnovatyj\NestedSets`.

Решение besnovatyj (2026-06-10): пп. 2–5 непринципиальны — приоритет: полноценная работа
текущей версии и нормы безопасности. Доки актуализируются по мере случая, идеи п.4
сохранены здесь.

**Фаза 7 — cutover.** ✅ 2026-06-10 — выполнена (коммит `f2e647d`):
- ✅ Git фасада ПЕРЕЕХАЛ из `src/nested-sets-manager/.git` в корень пакета (re-root:
  PHP-файлы как renames, история сохранена — `git log --follow` тянется до «global
  refactoring»); корневые файлы пакета (composer.json, esbuild.js, assets/, README,
  TODO.MD, docs/) впервые под версионированием. Тег `v1.0.0`.
- ✅ `src/widget/` удалён (живёт как `@besnovatyj/tree-widget-core`, история там).
- ✅ `src/nested-sets-core/` удалён целиком: `claude/` живёт как `besnovatyj/yii2-nested-sets`;
  `old/` (MenuRepository/MenuService) — в бэкапе и в `/workspace/TODO/NestedSetsOldSimple/`.
- ⚠️ Пропуск ревизии (найден besnovatyj, 2026-06-10): `old/README.MD` просил перенести более
  полную проверку `checkIntegrity` (ревизия сканировала только nested-sets-manager и widget).
  ✅ Перенесена: `NestedSetsRepository::checkIntegrity()` в yii2-nested-sets v1.1.0 (`2b153e4`,
  тег v1.1.0) — корень lft=1/depth=0, lft<rgt, уникальность, непрерывность, depth против
  родителя (стек по lft вместо legacy N+1), счётчик узлов; ColumnMap-aware, single/multi-tree.
  `actionCheckIntegrity` фасада делегирует ей вместо поиска одних дубликатов (`d90653e`),
  заодно ушли захардкоженные имена колонок и добавлен execute()-маппинг ошибок.
  Дослано ядро v1.3.1 (`0c5c4f4`): UI показывал только счётчик «Found N integrity problems»,
  выбрасывая presланные сервером сообщения — теперь модалка со списком всех проблем.
- ✅ `!!!Важное!!!.md` удалён — обе заметки закрыты (фаза 3; v1.3.0 + чистка $forms).
- `docs/oldest/` ОСТАВЛЕН в репо ядра (история; в npm-тарбол не попадает — files: dist/src/styles);
  идеи из него зафиксированы в ревизии выше.
- yii2-cms-documents: репо был в src/ по ошибке — besnovatyj исправил сам.

Исходный план фазы: Дополнение (besnovatyj, 2026-06-10): по итогу должны остаться нормальные
модули-пакеты с git-репозиториями В КОРНЯХ, не во вложенных поддиректориях — т.е. завести репо
в корне tree-manager (когда он похудеет) и убрать вложенный `src/nested-sets-manager/.git`
(он был «для отслеживания изменений, не для версионирования»; историю можно перенести
subtree-переносом или просто заархивировать — решение besnovatyj).
Удалить `src/widget/` (страховку) и `src/nested-sets-core/`
(`old/` — отдельное решение besnovatyj), разобрать исторические доки (`docs/oldest/`,
`!!!Важное!!!.md` — заметка «вынести универсальное из treeModule в Core» закрыта самим
фактом фазы 3). Удаление — только руками besnovatyj после 100% переноса функционала и заметок.

### Миграция инфраструктуры (besnovatyj, 2026-06-10)

Проблемы файловой системы (drvfs/9p на `/mnt/a`: усечение readdir, CRLF-шум, маскировка
git-статуса stat-кэшем — всё это уже стреляло в ходе фаз 1–7) повторились снова.
Решение: **мигрировать репозитории в GitHub и проект под WSL2 (ext4)**.
Готовность со стороны пакетов: у tree-widget-core, yii2-nested-sets и фасада репо в корнях,
теги расставлены, remote ещё нигде не настроен — добавить origin и push при миграции.

### Риски / на что смотреть

- **10 потребителей**: composer-имя и namespace фасада не меняются вообще — ломаться нечему,
  но фаза 0 (чеклист) обязательна перед и после каждой фазы.
- `dist` виджета закоммичен и потребляется `TreeAsset` — после фазы 2 источником становится
  dist фасада; при правках ядра не забывать пересборку (фасад бандлит ядро, как
  ckeditor5-filemanager).
- В PHP `TreeWidget` много конфигурации (endpoints, permissions, forms, ui, performance,
  persistence) — это фасадная зона, в npm-ядро не утаскивать.
- Контракт `ITreeDataSource` при выносе ядра НЕ менять (фаза 1 механическая); все улучшения
  контракта — только в фазе 4 отдельными коммитами.
