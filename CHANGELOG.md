# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

### Changed

- `StripeWebhookValidator::validate()` returns `ValidWebhook`/`InvalidWebhook`
  instead of the removed `WebhookValidationResult` factories.
- Mutation gate raised to `minMsi: 100`. Newly covered: exact rejection reasons
  for every webhook validation failure, the timestamp and event-id length
  boundaries, the start anchor of the event-type grammar, reference kind and
  foreign-provider branches for both payment and refund references, and the
  unsupported refund reason message. Six provably equivalent `preg_quote`
  mutants are ignored with a documented reason.
- `StripeGatewayConfig::$apiBaseUri` and `$apiVersion` export
  `non-empty-string`; the validated tolerance is `int<0, 86400>` and parsed
  signatures are a `list<non-empty-string>`.
- Provider comparisons now compare `PaymentProvider::value` strings instead of
  relying on PHP's loose object `!=`, which a strict-comparison rector rule
  would silently turn into an instance check.
- Property tests migrated from the frozen `rasuvaeff/property-testing` 2.x to
  `rasuvaeff/property-testing-testo` and now use signature-derived generators
  (`auto`), named example tuples and `Classify::cover()` distribution gates;
  `rasuvaeff/rector-named-literals` gates named-literal arguments.

## 0.1.0 — 2026-08-03

- Added Stripe PaymentIntent create, retrieve, capture and cancel operations.
- Added full and partial refund operations with provider-neutral mappings.
- Added exact-body Stripe webhook validation and sanitized event mapping.
- Added versioned redacted Stripe fixtures and contract/property tests.
