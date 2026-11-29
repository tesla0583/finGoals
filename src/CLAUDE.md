# FinGoals — контекст проекта для Claude Code

## О проекте

FinGoals — система управления финансовыми целями. Пользователь создаёт цели
(подушка безопасности, путешествие, машина и т.д.), пополняет их вручную или
через распределение полученного дохода по процентным правилам, снимает деньги
и сам завершает достигнутые цели.

Проект разрабатывается как портфолио-проект уровня **Senior Backend Developer**.
Приоритет — чистая архитектура, читаемый код, явные границы ответственности и
**финансовая целостность**. Это НЕ учебный CRUD-проект.

**Полный архитектурный дизайн: [docs/architecture.md](docs/architecture.md).**
Это источник правды по сущностям, схеме БД, бизнес-правилам и сценариям.
При расхождении с этим файлом — сообщить пользователю, не выбирать самостоятельно.

## Технологический стек

- PHP 8.4+, Laravel 13
- PostgreSQL
- Laravel Sanctum (аутентификация API; устанавливается в отдельной задаче)
- Redis (будет подключён позже, для кэша и очередей)
- Docker (окружение уже настроено, не трогать docker-compose без явного запроса)
- Git, Conventional Commits

## Архитектура: Modular Monolith

Модули по бизнес-доменам, каждый — самодостаточный вертикальный срез:

```
app/
  Shared/
    ValueObjects/      Money, Percentage
    Database/          TransactionRunner, UserScopedLock
  Modules/
    Ledger/            счета целей и неизменяемые проводки (без HTTP-слоя)
    Goals/             цели, жизненный цикл, пополнение/снятие
    IncomeDistribution/ правила распределения, доходы, подтверждение распределения
```

Типовая структура модуля: `Contracts/`, `Models/`, `Actions/`, `Services/`,
`Repositories/`, `DTO/`, `Enums/`, `Events/`, `Listeners/`, `Http/{Controllers,Requests,Resources}/`,
`Policies/`, `Exceptions/`, `routes.php`, `<Module>ServiceProvider.php`.

PSR-4 для `App\Modules\*` настроен в `composer.json`. Каждый модуль регистрирует
свой `ServiceProvider` в `bootstrap/providers.php`.

**Направление зависимостей:** `IncomeDistribution → Goals → Ledger`. Циклов нет.

**Правило границ:** модуль не использует Eloquent-модели другого модуля. Только
интерфейсы из папки `Contracts/` другого модуля.

## Слои и поток запроса

```
HTTP запрос
  → Controller (тонкий: только делегирование)
    → Form Request (валидация + authorize())
    → DTO::fromRequest()
    → Action->execute($dto)   ← открывает транзакцию БД
        → Service / Repository / Contracts другого модуля
        → Event (afterCommit, только побочные эффекты)
    → Resource (JSON-ответ)
```

- **Action** — один use case, один публичный метод `execute()`. Только Action
  открывает транзакцию.
- **Service** — переиспользуемая доменная логика. Транзакцию не открывает,
  работает внутри транзакции вызывающего Action.
- **Repository** — Actions и Services работают с интерфейсом, реализация
  (`Eloquent…Repository`) биндится в ServiceProvider модуля.

Если сомневаешься, Action это или Service — уточни у пользователя.

## Работа с деньгами

- Валюта одна — **TJS (сомони)**. Мультивалютности нет.
- Деньги хранятся в БД как `BIGINT` **в целых сомони**, поля называются `*_amount`
  (`target_amount`, `amount`, `final_amount`, `balance`).
- В коде — immutable Value Object `App\Shared\ValueObjects\Money` через Eloquent Cast.
  Голых int для денег в домене нет.
- Проценты — целые basis points (`percent_bp`, 10000 = 100%), VO `Percentage`.
- **Никогда не используй `float`/`decimal` для денег и процентов.**
- Все движения денег — только через модуль Ledger. `ledger_entries` неизменяемы
  (только INSERT). Баланс цели — `ledger_accounts.balance`, в таблице `goals` его нет.

## Финансовая целостность (обязательно)

- Изоляция READ COMMITTED + `SELECT … FOR UPDATE`.
- Порядок блокировок: `income → goals (id ASC) → ledger_accounts (id ASC)`.
- Лимит 100% правил — под `pg_advisory_xact_lock` по пользователю.
- Защита от повторного распределения: idempotency key + блокировка income с
  проверкой статуса + `UNIQUE(ledger_entries.income_allocation_id)`.
- Финансовые записи никогда не делаются в listeners/очередях.

Подробности — `docs/architecture.md`, раздел 7.

## Конвенции кода

- PSR-12
- DTO — `final readonly class`, фабрика `fromRequest()`/`fromArray()`
- Enums — нативные backed enums (`GoalStatus`, `IncomeStatus`, `LedgerEntryType`)
- Никаких толстых контроллеров и бизнес-правил в моделях (accessors/casts/relations — можно)
- SRP: каждый класс — одна причина для изменения
- Тесты — Pest или PHPUnit (уточнить у пользователя перед первым тестом).
  Feature-тесты на HTTP-уровне модуля, Unit-тесты на Actions/Services

## Roadmap

- [x] Архитектурный дизайн (`docs/architecture.md`)
- [ ] **Shared** — `Money`, `Percentage`, `TransactionRunner`, `UserScopedLock`
- [ ] **Ledger** — счета и проводки
- [ ] **Goals** — цели, жизненный цикл, пополнение/снятие
- [ ] **IncomeDistribution** — правила, доходы, рекомендация, подтверждение
- [ ] **Auth** — Sanctum

Обновляй этот список по мере завершения модулей.

## КРИТИЧЕСКИ ВАЖНО: правила работы для ИИ

1. **Не принимай архитектурные решения самостоятельно.** Если деталь не описана
   в задаче или в `docs/architecture.md` — остановись и спроси.
2. **Делай только то, что описано в конкретной задаче.** Не создавай классы
   «про запас», не реализуй следующий шаг заранее.
3. **Не добавляй composer/npm-зависимости** без явного разрешения в задаче.
4. **Не трогай миграции/файлы других модулей**, если это не часть задачи.
5. Если задача противоречит этому файлу или `docs/architecture.md` — сообщи явно.
6. Каждую задачу заканчивай кратким резюме: какие файлы созданы/изменены и что
   осталось для следующего шага.

## Git / коммиты

Conventional Commits (`feat:`, `fix:`, `refactor:`, `test:`, `chore:`, `docs:`).
Скоуп — имя модуля:

```
feat(ledger): add ledger accounts and entries
```

Коммит предлагается только после того, как пользователь подтвердил код в ревью —
сам ИИ коммиты не делает.
