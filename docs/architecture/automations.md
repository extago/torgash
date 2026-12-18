# Automations (torgash.automations)

Architecture rules moved out of CLAUDE.md (2026-09-30), verbatim. CLAUDE.md keeps a one-line index;
this file is the reasoning. Read it before changing anything it covers.

## Automations (torgash.automations)

A rule is trigger → delay → conditions → actions. Triggers are HOOK NAMES, not
an invented event registry (`checkout.order.changed` and friends, extended via
`automations.triggers`); an action is a class behind `automations.actions`, so a
vendor-specific integration stays thin — the engine owns the trigger, delay,
conditions, retries and the run log. Conditions have the same shape as the
shipping module's (`kind`/`operator`/`value` + `describe()` in words) but their
own code: those interrogate a cart, these a placed order, and automations must
not depend on a module a digital shop uninstalls.

Non-negotiables, each with a test: conditions are re-checked when the rule
actually RUNS (after the delay the order may have been paid or cancelled); the
`Idempotency-Key` is minted once per trigger so all three attempts carry the
same one; a webhook URL is refused when any of the host's addresses is
loopback/private/reserved and redirects are never followed (`Actions\Ssrf` —
169.254.169.254 is the cloud metadata endpoint); and the body template is NOT
Blade — `Torgash\Automations\Template` substitutes dotted paths and repeats
`{{#order.items}}…{{/order.items}}`, escaping values for JSON, because
compiling admin-typed text would make the rule editor a way to run code.

**Rules do not chain.** An internal action edits the order, which announces a
change, which is a trigger — so while a rule runs, no rules are queued
(`RuleGuard`, and `RunRule` flushes `OrderChanges` inside that window). Depth
counters were the alternative; this one fits in a sentence. An action that
changes the order goes through the shop's own code, never its own copy:
`set_status` calls `Torgash\Checkout\Orders\OrderStatusChanger`, which is what
the admin's own status select calls. **An exported rule template carries no URL
and no header value** — both are always shop-specific, the import asks for them
by name, and the imported rule arrives disabled.

**A rule is about a SUBJECT, and the event says which** (`Subjects\Subject`,
registry `automations.subjects`, answered by whoever owns the data): this module
registers `order` itself, `torgash.enquiries` registers `enquiry`
(`Enquiries\Automations\EnquirySubject`) — its events, its conditions DECLARED
as data (`kind => label, operators, input: list|amount|categories|text|csv|none,
options, bare`), its variables grouped for the picker, `refs()` for the run log.
The rule stores nothing new (`Rule::subjectKey()` reads the event); the form
switches conditions, actions and variables as the event changes; `sync()` and
template import keep only what the rule's subject understands. Subjects are
asked in `app->booted()`, since boot order is not ours. An action says which
subjects it can act on (`Action::subjects()`, [] = any — webhook, Telegram) and
may DECLARE its settings (`HasFields`: a status, a manager), which is how a
module adds one without touching this form; one used on the wrong subject is
refused in the run log, never guessed at. The run log carries `subject` +
`subject_id` (`order_id` kept for order runs). Enquiry events are hooks the
module announces anyway, plus two it gained for this: a status change announced
by the MODEL (`enquiries.enquiry.status_changed`, every door alike) and
`enquiries.enquiry.overdue` — `Enquiries\Overdue`, every five minutes, by the
inbox's own `reply_within_hours`, ONCE per wait (`overdue_announced_at` compared
with when the wait began, so the customer writing again re-arms it).

**Telegram is an action of its own, not a webhook**, only because the bot token
is part of the Bot API's URL: as a webhook it would sit in the URL field, the
run log and every export. Here it is a credential — never drawn back into the
form (a blank box keeps it, matched by the action row's id), masked in the log,
asked for by name on import. Text goes through `Template::render(..., HTML)`
with `parse_mode=HTML`: the admin's tags stay tags, a customer's `<b>` stays
text. Variables for a PERSON exist beside the machine ones (`total_formatted`,
`status_label`, `admin_url`), and the picker is a card beside the form that
inserts where the cursor was — its braces are built in JavaScript, since Blade
reads a literal pair in a template as its own echo (it did, twice).

- **A message links what it names (2026-10-31)**: `order.admin_url` is the
  order's card, `item.url` the product's own address on the storefront and
  `item.admin_url` its card in the admin ('' once the product is gone —
  `Context::forOrder` looks the lines' products up in ONE query). Written as
  `<a href="{{ item.url }}">` in a Telegram text: values are HTML-escaped,
  and an address escapes to itself.
  A line also says what the product IS (`Context::line`): `item.image_url`,
  `item.variation` ("black, 256 GB" — the answers on the group's variation
  axes), `item.features.<CODE>` (a characteristic by its code, the shop's
  rows only — the product's own free-text rows have no code) and
  `item.features_text`, `item.brand`, `item.weight` (grams),
  `item.options_text` and, for a part of a configured product,
  `item.option_label` / `item.is_part`. The template has no nested loops,
  so lists are joined into one string. Products are loaded in ONE query
  with their media and characteristics, never one per line.
- **A block over a value (2026-10-31)**: `SafeTemplate` prints
  `{{#path}}…{{/path}}` once when `path` is a non-empty scalar (not null,
  '', false, 0) and not at all when it is empty, and resolves a block's body
  with the row it is in — so `{{#item.options_text}}` inside the lines' loop
  reads the line. Its inverse `{{^path}}…{{/path}}` (2026-11-01) prints once
  when the value is empty or the list has no rows — "if there is — this,
  if not — that". Still no nested loops of the same name.
- **What it was and who did it (2026-11-01)**: a subject's `$fire($event,
  $model, $changed, $before)` hands the changed fields' RAW earlier values
  (plain data, it rides the queue); the provider adds `Actor::now()` — a
  signed-in staff member by name, a request with a session = the customer,
  no session (callback, job, console) = the system — taken at the moment
  of the change, since the queued job has no request to ask. `RunRule`
  carries both as `$moment`; a subject with `before(Model, array)` says
  them in its context's words, and `before.*` falls back to the current
  value for whatever did not change (a test run included).
  `checkout.order_status_changed` carries `from_code` for it — the row in
  `from_status` may be gone.
- **How an order was placed (2026-11-01)**: `m_checkout_orders.source`
  (`OrderSource`: checkout, one_click, admin, api, exchange), written once
  by `PlaceOrder` (`source:` argument; unsaid = admin when `$as`, else
  checkout). NULL on older orders = not recorded, matched by no condition.
- **Customer-facing actions (2026-11-01)**: `email` (EmailAction) sends
  core's letter `automations.letter` (`editable: false`, words are the
  rule's, the text a BLOCK so line breaks survive) through `Letters::send`
  to the subject's own `email`, in its `locale`, the subject in the context
  as `record` so the storefront/theme/domain are its. `note` writes an
  order's line to OrderLog; anything else is offered on `automations.note`
  (filter, `{subject, text, rule}` → true when written) — enquiries append
  a dated line to `notes`. HasFields now draws `text` / `textarea` (full
  width, `help`) besides `select`. Conditions `customer_orders`
  (first/repeat by `customer_ref`, merged shells not counted) and `stock`
  (a line short when its product is gone, below zero once deducted, or
  below the line's qty while not deducted).
- **Running low, asked per ORDER (2026-11-01)**: never by watching stock
  moves — `LowStock::left()` is what the order leaves per product (an
  order not yet deducted counted as if it were; lines of one product share
  the shelf), `state()` low / out / oversold against `threshold()` (the
  module's `low_stock_threshold`, 0 = catalogue's `stock_low_threshold`).
  Context `item.stock|low_stock|stock_state`, `order.low_stock_count|text`;
  conditions `stock.some_low` / `some_out`; preset `08-low-stock`.
- **Formats (2026-11-01)**: `{{ path | lower | trim }}` — SafeTemplate's
  FILTERS (lower, upper, trim, digits, phone, int, url), applied before the
  escaping; an unknown name is skipped, not printed.
- **Ready-made rules (2026-11-01)**: `presets/*.json` in the module, the
  RuleTemplate shape with words as `{en, ru, uk}` maps, flattened to
  `content_base_locale()` (the rule's text becomes the shop's own) and sent
  through the same import review. A Telegram need left blank takes the
  newest bot+chat the shop already has (`RuleTemplate::knownBot()`).
- **A receiver not reached is retried per ACTION (2026-10-31)**: an action
  answers `retry => true` (a connection error, 429, 5xx — never a 4xx);
  `RunRule` logs the attempt as `retry` and queues a copy of itself for that
  one action (`onlyActionId`, `attempt`) after `retry_minutes`, up to
  `retries` times (module settings), then the row says failed. The queue's
  own `$tries` is 1: a re-run of the whole job would deliver the other
  actions twice. Telegram tries a dropped connection three times at once
  first (`Http::retry`, connection errors only — a message Telegram took
  but did not confirm would be sent twice).

**An action that GIVES something is idempotent by the run's key, in its own
table** (`torgash.points`' `GivePointsAction`, PLAN §74): the `Idempotency-Key`
protects a receiver over HTTP; an internal action that adds — points to a
balance — has no receiver to refuse a repeat, so it writes the key (plus the
action's id: one rule may give twice) into a unique column of the row it
creates and answers SKIPPED when the row is there.

**A rule about products is about a LIST, worked out once per act** (PLAN
§64.2, `ProductWatch` → `ProductBatch` → `Subjects\ProductSubject`). Stock
movements (`catalog.stock.moved`) and price changes
(`catalog.product.price_changed`, announced by the Product model) are only
NOTED while a request or a job runs; when it ends (`terminating`, the queue's
and the console's "finished") the products are read once and those that
CROSSED a line — ran low, ran out, came back, changed their price — go to the
rules together, one batch per event. Never a level ("stock ≤ 3"), never one
run per product: an import must not be three thousand messages. "Before" is
"now" less everything that moved, so it holds for a product on its own column
and for one kept per warehouse; a product created in the act is left out
(`catalog.product.created`); with no enabled rule asking, nothing is read or
written. The listeners RESOLVE the watch when called — it holds one act's
notes. A product rule's conditions narrow the batch the run holds
(`ProductBatch::narrow`), and so does its quiet period.

**"Running low" has one line per product** — `LowStock::thresholds()`: the
product's own (`Product::lowStockThreshold()`, catalog's column), else the
module's setting, else the catalogue's; never less than what it sold in
`low_stock_days` (`catalog.products.sold`, answered by whoever keeps a record
of sales). The order's Stock condition, `item.low_stock` and the "runs low"
event all read it — never `LowStock::threshold()` alone for a known product.

**A quiet period is the SUBJECT's memory** (`Rule::quiet_minutes`,
`BaseSubject::quiet()`): the run log for one order or enquiry, a row per
product for a batch (`m_automations_product_marks`, written when asked — so a
retry of one action and the form's "Test" never ask).

**A button under a Telegram message is a PERSON's act through an existing
action** (PLAN §64.1, `Telegram\Buttons`, `Telegram\Updates`). A button
stores `type|field|value` of an action the subject already has (one with a
single select field; `@me` is whoever pressed; `note` writes the button's
name) — never logic of its own, so a status set from a phone goes through
`OrderStatusChanger` like every other. Whoever pressed is found by the linked
Telegram account (`m_automations_telegram_users`, tied with a one-use code
shown to the signed-in staff member), must be staff, and must hold the
subject's `pressPermission()` — asked at EVERY press. The act runs with that
user as `auth()->user()` and a rule name of "Ivan (via Telegram)", and it is
NOT under `RuleGuard`: a person acted, so rules waiting for the change fire.
Pressed once — claimed by an atomic update of the message row, released if
the act failed. Presses arrive by asking (`automations:telegram-poll`, bots
of enabled rules with buttons only) or by Telegram's call (a route outside
`web`; the proof is the secret header, never the address). The bot's token in
`m_automations_telegram_bots` is encrypted and the row is found by its hash;
nothing built from a Bot API response is printed without `Bot::mask()`.

**A LINK button is not an act** (`open||`, `Buttons::links()`): it opens the
subject's admin page (`Subject::refs()`), Telegram handles it alone — no
`Message` row, no listening bot, no linked account — and it stays after another
button was pressed. An address Telegram refuses (localhost) goes as text. A
message about several products has no one page, so it gets no link.
