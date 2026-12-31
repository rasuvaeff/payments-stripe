# AGENTS.md — payments-stripe

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/payments-stripe` is a framework-free Stripe PaymentIntent, refund and
webhook adapter. Its public namespace is `Rasuvaeff\PaymentsStripe`; it
implements provider-neutral gateway contracts using transport primitives from
`rasuvaeff/payments`, without depending on the Stripe SDK.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Exact bytes and pinned semantics.** Verify Stripe signatures over the
   untouched raw body and keep response mappings aligned with the pinned API
   version plus the versioned, redacted fixtures.
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library). `make test-coverage` and
`make mutation` bootstrap `pcov` inside the container.

## Invariants & gotchas

- **`requires_payment_method` maps to `RequiresPaymentMethod`, never `Failed`.**
  Stripe parks a declined intent there and the customer can pay it with another
  card, so the same intent still reaches `succeeded`; `Failed` is terminal in
  the core enum. The decline travels in `$attempt->failure`.
- **Stripe Connect is refused, not mapped.** The payload mapper throws
  `UnsupportedWebhookEventException` for any event carrying `account`. Connected
  accounts share this endpoint and this signing secret, so without that check a
  foreign account's `pi_…` is indistinguishable from the merchant's own.
- **`paymentMethod` is optional.** Omitted means the deferred flow:
  `automatic_payment_methods[enabled]=true`, `confirm=false`, and
  `ConfirmOnClient` carries the client secret. `ConfirmOnClient` is exposed for
  `Pending`, `RequiresPaymentMethod` and `RequiresAction` — never for a terminal
  state, and never over a more specific `next_action`.
- **Secret carriers redact dumps.** `StripeCredentials`, `StripeWebhookSecret`
  and `ConfirmOnClient` define `__debugInfo()` and refuse `__serialize()`.
  `__debugInfo()` keys are the mangled private-property names
  (`"\0" . self::class . "\0prop"`): Symfony VarDumper overlays them on an
  `(array)` cast, and a plain key would leave the clear value beside the mask.
  `#[\SensitiveParameter]` covers stack traces only — keep both.

- Money is integer ISO 4217 minor units. Never use floats or assume two
  decimal places. Every amount crosses `Internal\StripeAmount`: ISK/UGX x100 out
  and /100 in, MGA /100 out (refused unless divisible by 100) and x100 in,
  BHD/JOD/KWD/OMR/TND refused unless divisible by 10. A new currency rule goes
  there, with a row in the README table. `StripeAmountTest` checks it against
  `fixtures/currencies/stripe-amounts.json` (ISO 4217 + Stripe's page copied as
  data): refresh that file from the sources, never from `src/`.
- Stripe objects are parsed by `Internal\StripeSchema` (`rasuvaeff/schema`,
  unknown keys stripped). Text bounds equal the byte caps of the core value
  objects, so a parsed value never trips one; the mapper properties draw from
  the same schemas — keep both sides in one change. Schema patterns anchor with
  `$`, so ids are re-checked with `\z` in `StripeResponseMapper::assertId()`,
  the redirect URL and `next_action.type` in `StripeSchema::assertRedirectUrl()`
  and `assertActionType()`.
- Mappers wrap core value-object `InvalidArgumentException` into
  `MalformedResponseException`; the event-type extractor returns null, never
  throws. Anything else escaping a mapper is answered 503 and redelivered forever.
- `confirmation_method=manual` intents are confirmed by `confirmPayment()`;
  never hand their client secret to the browser.
- Stripe requests use `FormRequestBuilder`; credentials stay in headers and
  never enter URIs, logs, exceptions, diagnostics or fixtures.
- `PaymentReference` accepts only Stripe `pi_*` IDs and `payment_intent` kind;
  refunds use `re_*` and `refund`.
- Signature validation uses `timestamp.rawBody`, HMAC-SHA256, constant-time
  comparison and the injected PSR-20 clock. Never normalize JSON first.
- Mappers retain normalized state and allow-listed diagnostics only. Raw webhook
  payloads and `client_secret` values must not cross the durable boundary.
- `fixtures/v1/` is a public compatibility surface: keep it redacted,
  deterministic and byte-stable. Create a new version for incompatible shapes.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- Validation patterns anchor with `\z`, never `$`.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Before the first tag

The first release is 0.1.0; the release PR renames `## Unreleased` to
`## 0.1.0 — date`. Order matters:

- `rasuvaeff/payments` 0.3.0 and `rasuvaeff/payments-testing` 0.2.0 must be on
  Packagist first. `composer.json` requires `^0.3` / `^0.2`; until they are
  published every CI job fails at `composer install`, and the tag goes only on
  a green CI. Locally the branches are consumed through a path-repository
  overlay (`COMPOSER=composer.local.json`, git-excluded).
- One `composer test:integration` run with a test-mode key (create, confirm,
  refund; one-step confirm without `return_url`, the 402 shape), plus one
  5 UGX payment sent as `amount=500` checked in the Dashboard (Stripe's page
  lists UGX both as zero-decimal and as a two-decimal special case).

## When you finish

- Update `README.md` and `README.ru.md` together, plus fixtures/examples when
  provider usage changes; update `CHANGELOG.md` when releasing.
- Re-run `composer build`; for API or release changes, also run
  `make release-check` and report the output.
