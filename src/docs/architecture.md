# FinGoals — архитектурный дизайн

> Статус: согласован с владельцем проекта полностью.
> Стиль: Modular Monolith на Laravel 13 / PHP 8.4 / PostgreSQL.

## 0. Ключевые решения (кратко)

| Тема | Решение |
|---|---|
| Валюта | Только TJS (сомони) |
| Хранение денег | `BIGINT`, целые сомони, поля `*_amount`. В коде — VO `Money`. Float/decimal запрещены |
| Проценты | Целое число в basis points (`percent_bp`, 0..10000; 10000 = 100%). VO `Percentage` |
| Баланс цели | Живёт в модуле Ledger (`ledger_accounts.balance`), а не в `goals` |
| Движения денег | Только через Ledger, записи неизменяемы (только INSERT) |
| Округление рекомендаций | `round` half-up до целого сомони |
| Отмена распределения | **Не существует.** «Пропустить месяц» = ввести 0 в итоговую сумму |
| Транзакции | READ COMMITTED + пессимистичные блокировки `SELECT … FOR UPDATE` |
| Категории целей | Не нужны |

---

## 1. Domain Model

| Модуль | Сущность | Тип | Ответственность |
|---|---|---|---|
| **Goals** | `Goal` | Aggregate root | Название, описание, обложка, целевая сумма, срок, жизненный цикл, ссылка на правило |
| **Ledger** | `LedgerAccount` | Aggregate root | Счёт цели с балансом. Один счёт на цель. Защищает инвариант `balance >= 0` |
| | `LedgerEntry` | Entity (immutable) | Одно движение денег |
| **IncomeDistribution** | `DistributionRule` | Entity | Самостоятельное правило «N % от дохода». Одно правило можно прикрепить к нескольким целям |
| | `Income` | Aggregate root | Полученный доход и статус его распределения (`draft → confirmed`) |
| | `IncomeAllocation` | Entity (часть Income) | Строка распределения: снимок процента, `recommended_amount`, `final_amount` |
| **Shared** | `Money`, `Percentage` | Value Objects | Целочисленная арифметика без float |

### Жизненный цикл цели

```
                 (balance ≥ target)              (balance = 0)
   active ─────────────────────────► completed ─────────────────► archived
     │
     └──────────(balance = 0)───────► cancelled
```

| Статус | Смысл | Пополнение | Снятие | Правило работает |
|---|---|---|---|---|
| `active` | Копим | да | да | да |
| `completed` | Накопили, деньги ещё на цели | нет | да | нет |
| `archived` | Цель закрыта, деньги потрачены (только для отчётов) | нет | нет | нет |
| `cancelled` | Цель больше не актуальна (отменить можно только при балансе 0) | нет | нет | нет |

`archived` и `cancelled` — терминальные статусы: возврата из них нет.

### Правила распределения

- Правило создаётся отдельно от цели (например, «Машина — 20 %», «Подушка — 10 %»).
- У цели может быть **не больше одного** правила (`goals.distribution_rule_id`, nullable).
- Одно правило можно прикрепить к **нескольким** целям одновременно. Каждая активная цель получает этот процент.
- Правило «работает» для цели только пока цель в статусе `active`. Откреплять правило при завершении цели не нужно.

---

## 2. ER-диаграмма

```mermaid
erDiagram
    users ||--o{ goals : owns
    users ||--o{ distribution_rules : configures
    users ||--o{ incomes : receives

    distribution_rules |o--o{ goals : "attached to (0..1 per goal)"
    goals ||--|| ledger_accounts : "has one"
    ledger_accounts ||--o{ ledger_entries : records

    incomes ||--|{ income_allocations : "split into"
    goals ||--o{ income_allocations : targets
    distribution_rules ||--o{ income_allocations : "snapshot from"
    income_allocations ||--o| ledger_entries : "posted as (unique)"

    goals {
        bigint id PK
        bigint user_id FK
        bigint distribution_rule_id FK "NULL"
        string title
        text description "NULL"
        string cover_image_path "NULL"
        bigint target_amount "CHECK > 0"
        date deadline_on "NULL"
        string status "active|completed|archived|cancelled"
        timestamp completed_at "NULL"
        timestamp archived_at "NULL"
        timestamp cancelled_at "NULL"
        timestamps
    }
    distribution_rules {
        bigint id PK
        bigint user_id FK
        string name
        int percent_bp "CHECK 1..10000"
        timestamps
        timestamp deleted_at "NULL, soft delete"
    }
    ledger_accounts {
        bigint id PK
        bigint goal_id FK "UNIQUE"
        bigint user_id FK
        bigint balance "CHECK >= 0"
        timestamps
    }
    ledger_entries {
        bigint id PK
        bigint ledger_account_id FK
        string type "deposit|withdrawal|allocation"
        bigint amount "signed, CHECK != 0"
        bigint balance_after "CHECK >= 0"
        bigint income_allocation_id FK "UNIQUE, NULL"
        uuid idempotency_key "UNIQUE(account, key), NULL"
        text note "NULL"
        timestamp occurred_at
        timestamp created_at "без updated_at"
    }
    incomes {
        bigint id PK
        bigint user_id FK
        bigint amount "CHECK > 0"
        date received_on
        string status "draft|confirmed"
        uuid idempotency_key "UNIQUE(user, key)"
        timestamp confirmed_at "NULL"
        timestamps
    }
    income_allocations {
        bigint id PK
        bigint income_id FK
        bigint goal_id FK
        bigint distribution_rule_id FK
        int percent_bp_snapshot
        bigint recommended_amount "CHECK >= 0"
        bigint final_amount "CHECK >= 0"
        timestamps
    }
```

### Constraints и индексы

- `ledger_entries.income_allocation_id` — `UNIQUE`. Главная гарантия на уровне БД: одна строка распределения проводится в Ledger не больше одного раза.
- `ledger_entries (ledger_account_id, idempotency_key)` — `UNIQUE` для защиты ручных операций от повторов.
- `incomes (user_id, idempotency_key)` — `UNIQUE`.
- `income_allocations (income_id, goal_id)` — `UNIQUE`.
- `ledger_accounts.balance >= 0` и `ledger_entries.balance_after >= 0` — `CHECK`.
- Внешние ключи на финансовые таблицы — `RESTRICT`, без каскадного удаления.
  Исключение: `income_allocations.income_id` — `CASCADE`, чтобы удалять `draft`-доход вместе со строками.
  Подтверждённый доход так удалить нельзя: на его строки ссылаются `ledger_entries` с `RESTRICT`.
- Индекс `goals (user_id, status)` для выборки активных целей при расчёте.

---

## 3. Модули и зависимости

```
IncomeDistribution ──► Goals ──► Ledger
       (только через публичные интерфейсы из папки Contracts/)
```

- **Ledger** — нижний слой. Знает только о счетах и проводках, о целях и доходах не знает.
  Публичный API: `LedgerInterface` — `openAccount`, `post`, `balanceOf`, `lockAccount`.
- **Goals** зависит от Ledger. Все пополнения и снятия, ручные и из распределения, идут через одну точку:
  `GoalFundsServiceInterface` — `deposit`, `withdraw`, `allocate`. Внутри: блокировка цели → проверка статуса → `Ledger::post`.
  Для чтения: `GoalQueryInterface` (активные цели пользователя с их правилами).
- **IncomeDistribution** зависит от Goals. В Ledger напрямую не обращается.
- Циклов нет. Модуль не читает Eloquent-модели другого модуля.

> Замечание: `goals.distribution_rule_id` — FK из таблицы Goals на таблицу IncomeDistribution. На уровне кода Goals хранит только id правила и не использует модель `DistributionRule`. Процент правила читает IncomeDistribution.

---

## 4. Бизнес-правила

**Деньги и Ledger**
1. Все суммы — целые сомони (`BIGINT`), в коде `Money`.
2. `LedgerEntry` неизменяем: никаких UPDATE и DELETE.
3. Инвариант: `ledger_accounts.balance = SUM(ledger_entries.amount)`. Страховка в БД — `CHECK (balance >= 0)`.
4. Снять можно не больше текущего баланса. Проверка выполняется под блокировкой счёта.

**Цели**

5. Пополнять (вручную или распределением) можно только `active` цель.
6. Снимать можно с `active` и `completed`. С `archived` нельзя.
7. `active → completed` — только по действию пользователя и только при `balance >= target_amount`.
8. `completed → archived` — только при `balance = 0` (деньги потрачены).
9. `active → cancelled` — по действию пользователя и только при `balance = 0` (сначала снять деньги).
10. Целевую сумму можно менять только у `active` цели. Изменение не затрагивает Ledger.
11. Цель с проводками физически не удаляется.

**Правила распределения**

12. У цели не больше одного правила. Одно правило можно прикрепить к нескольким целям.
13. Лимит: сумма `percent_bp` правил по всем **активным** целям пользователя ≤ 10000.
    Правило, прикреплённое к 3 активным целям, учитывается 3 раза (правило 20 % → 60 % в лимите).
    Проверяется при прикреплении правила к цели и при изменении процента правила.
14. Изменение правила влияет только на будущие доходы: в `income_allocations` хранится снимок `percent_bp_snapshot`.
15. Процент правила можно изменить, а само правило — удалить, даже если оно прикреплено к активным целям.
    Сервер не применяет изменение без явного подтверждения: сначала возвращает список затронутых целей,
    и только повторный запрос с `confirmed: true` сохраняет изменение (см. сценарий F).
    При удалении правило мягко удаляется (`deleted_at`), у целей `distribution_rule_id` обнуляется,
    история распределений сохраняет ссылку на правило и снимок процента.

**Доходы и распределение**

16. При создании дохода рекомендации считаются один раз по всем активным целям с правилом и сохраняются (`recommended_amount = final_amount`).
17. `recommended_amount = round(amount × percent_bp / 10000)`, half-up.
18. Пока доход в `draft`, пользователь меняет только `final_amount` (в том числе ставит 0 — «пропустить месяц»). `recommended_amount` не меняется никогда.
19. В распределении участвуют только цели с правилом. Добавить цель без правила нельзя.
20. `SUM(final_amount) ≤ income.amount`.
21. Подтверждение (`draft → confirmed`) выполняется ровно один раз и в той же транзакции создаёт проводки `allocation`. Строки с `final_amount = 0` проводок не создают, но остаются в истории.
22. Подтверждённый доход неизменяем. Отмены распределения нет: лишнее пользователь снимает обычной операцией `withdrawal`.
23. `draft`-доход можно удалить (например, введён по ошибке). Проводок у него нет, поэтому удаление физическое, вместе со строками распределения.

---

## 5. Сценарии

### A. Ручное пополнение / снятие
```
DepositToGoalAction / WithdrawFromGoalAction (Goals)
  BEGIN
    goals: SELECT … FOR UPDATE → проверка статуса (правила 5, 6)
    Ledger::post()
      ledger_accounts: SELECT … FOR UPDATE
      проверка баланса (для withdrawal)
      INSERT ledger_entries (amount, balance_after, idempotency_key)
      UPDATE ledger_accounts.balance
  COMMIT → событие GoalFundsChanged (afterCommit)
```
Повтор с тем же `Idempotency-Key` возвращает уже созданную проводку.

### B. Ввод дохода и расчёт рекомендации
```
CreateIncomeAction (IncomeDistribution)
  BEGIN
    INSERT incomes (status = draft, idempotency_key)
    GoalQueryInterface → активные цели пользователя с правилом
    AllocationCalculator (чистый сервис без БД) → строки с round
    INSERT income_allocations (percent_bp_snapshot, recommended = final)
  COMMIT
```

### C. Корректировка сумм
`UpdateAllocationAmountsAction`: блокирует income → проверяет `status = draft` → проверяет правило 20 → обновляет только `final_amount`.

`DeleteIncomeAction`: блокирует income (`FOR UPDATE`) → проверяет `status = draft` → удаляет.
Блокировка нужна, чтобы удаление не пересеклось с параллельным подтверждением.

### D. Подтверждение распределения
```
ConfirmIncomeDistributionAction
  BEGIN
    incomes: SELECT … FOR UPDATE
      status = confirmed → вернуть текущий результат (идемпотентно)
    повторная проверка SUM(final) ≤ amount
    для каждой строки с final > 0, по goal_id ASC:
      GoalFundsService::allocate(goal_id, final_amount, allocation_id)
        → lock goal → assert active → Ledger::post(income_allocation_id)
    UPDATE incomes SET status = confirmed, confirmed_at = now()
  COMMIT → событие IncomeDistributionConfirmed (afterCommit)
```
Если цель из распределения уже не `active`, откатывается всё («всё или ничего»), и пользователь получает ошибку с указанием цели.

### E. Завершение / архивация / отмена цели
```
CompleteGoalAction
  BEGIN
    goals: SELECT … FOR UPDATE → assert active
    Ledger::lockAccount() → balance ≥ target?    ← блокировка счёта, чтобы параллельное снятие
    UPDATE goals SET status = completed            не прошло между проверкой и сменой статуса
  COMMIT
```
`ArchiveGoalAction` (из `completed`) и `CancelGoalAction` (из `active`) устроены так же, с проверкой `balance = 0`.

### F. Правила
`CreateRuleAction`, `UpdateRulePercentAction`, `DeleteRuleAction`, `AttachRuleToGoalAction`, `DetachRuleFromGoalAction`.
Изменение процента и прикрепление выполняются под `pg_advisory_xact_lock(user_id)` с проверкой лимита из правила 13.

Изменение и удаление правила (правило 15):
```
1. PATCH /rules/{id}  или  DELETE /rules/{id}   (без confirmed)
     → правило прикреплено хотя бы к одной цели?
         да:  409 Conflict + список затронутых целей; ничего не меняется
         нет: изменение применяется сразу (подтверждать нечего)
2. Клиент показывает список, пользователь подтверждает
3. Тот же запрос с confirmed: true
     BEGIN
       pg_advisory_xact_lock(user_id)
       PATCH:  пересчёт лимита по активным целям с новым процентом
       DELETE: goals.distribution_rule_id = NULL (через публичный интерфейс Goals),
               rule.deleted_at = now()
     COMMIT
```
Список затронутых целей формируется в момент запроса. Если между шагами 1 и 3 к правилу
прикрепили новую цель, пользователь её не увидит. Для персонального приложения это приемлемо.
Обнуление `distribution_rule_id` у целей идёт через публичный интерфейс Goals, а не прямым UPDATE таблицы `goals`.

---

## 6. Структура модулей

```
app/
  Shared/
    ValueObjects/      Money, Percentage
    Database/          TransactionRunner (ретрай deadlock), UserScopedLock (advisory lock)
  Modules/
    Ledger/
      Contracts/       LedgerInterface                  ← публичный API
      Models/          LedgerAccount, LedgerEntry
      Services/        LedgerService
      Repositories/    LedgerAccountRepositoryInterface, EloquentLedgerAccountRepository
      DTO/             PostingData
      Enums/           LedgerEntryType
      Exceptions/      InsufficientFundsException, DuplicatePostingException
      LedgerServiceProvider.php                         (без HTTP-слоя)
    Goals/
      Contracts/       GoalFundsServiceInterface, GoalQueryInterface
      Models/          Goal
      Actions/         CreateGoal, UpdateGoal, CompleteGoal, ArchiveGoal, CancelGoal,
                       DepositToGoal, WithdrawFromGoal
      Services/        GoalFundsService, GoalProgressService (только расчёт %, остатка)
      Repositories/ DTO/ Enums/ Events/ Http/ Policies/
      routes.php, GoalsServiceProvider.php
    IncomeDistribution/
      Models/          DistributionRule, Income, IncomeAllocation
      Actions/         CreateRule, UpdateRulePercent, DeleteRule, AttachRuleToGoal, DetachRuleFromGoal,
                       CreateIncome, UpdateAllocationAmounts, ConfirmIncomeDistribution, DeleteIncome
      Services/        AllocationCalculator (чистый), RuleLimitGuard
      Repositories/ DTO/ Enums/ Events/ Http/ Policies/
      routes.php, IncomeDistributionServiceProvider.php
```

Аутентификация — Laravel Sanctum (разрешено, ставится в задаче реализации auth).

---

## 7. Финансовая целостность и конкурентность

**7.1. Ledger: одинарная запись с `balance_after`.** Деньги приходят извне системы, второй стороны проводки внутри домена нет, поэтому double-entry избыточен. `balance_after` позволяет проверить историю без пересчёта всей суммы.

**7.2. Границы транзакций.** Транзакцию открывает только Action. Сервисы проверяют, что уже находятся внутри транзакции, и сами её не открывают. Уровень изоляции — READ COMMITTED, конкурентность решается явными блокировками. SERIALIZABLE не используем: он требует ретраев на каждую serialization failure без выгоды при точечных блокировках.

**7.3. Лимит 100 %.** Два параллельных прикрепления правил оба увидят старую сумму и оба пройдут. Решение: `pg_advisory_xact_lock(<namespace>, user_id)` перед проверкой. Блокировка не трогает таблицу `users` и снимается при COMMIT.

**7.4. Порядок блокировок (защита от deadlock).** Глобально: `income → goals (по id ASC) → ledger_accounts (по id ASC)`. `TransactionRunner` делает 2–3 ретрая на SQLSTATE `40P01`.

**7.5. Защита от повторного распределения одного дохода.**
1. `Idempotency-Key` при создании дохода: ретрай не создаст второй `income`.
2. `FOR UPDATE` + проверка `status = draft` при подтверждении: вторая транзакция дождётся первой и увидит `confirmed`.
3. `UNIQUE(ledger_entries.income_allocation_id)`: даже при ошибке в коде БД не пропустит вторую проводку.

Сознательный повторный ввод того же дохода с новым ключом бизнес-защитой не закрывается (решение владельца).

**7.6. События** используются только для побочных эффектов и отправляются `afterCommit`. Финансовые записи никогда не идут через listeners или очереди.

**7.7. Опционально:** триггер в PostgreSQL, запрещающий UPDATE/DELETE на `ledger_entries`.

**Риски**
- Расхождение `balance` и `SUM(entries)` при ручных правках БД. Нужна команда сверки (будущая задача).
- JSON и `BIGINT` > 2^53: для сомони недостижимо, суммы отдаём целыми числами.

---

## 8. Принятые решения по уточнениям

- **Мягкое удаление правила.** `income_allocations` ссылается на правило внешним ключом,
  поэтому правило не стирается, а помечается `deleted_at`. У целей `distribution_rule_id` обнуляется,
  история распределений сохраняет и ссылку на правило, и снимок процента.
- **Подтверждение изменения правила на сервере.** `PATCH`/`DELETE` правила, прикреплённого к целям,
  без `confirmed: true` возвращает `409 Conflict` со списком затронутых целей. Требование «сначала
  показать пользователю» гарантирует бэкенд, а не клиент.
