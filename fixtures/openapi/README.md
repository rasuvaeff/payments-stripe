# Minimized Stripe OpenAPI fixture

`stripe-payments.json` is a hand-minimized OpenAPI 3.1 document covering the
two read paths this package's response mapper consumes:
`GET /v1/payment_intents/{intent}` and `GET /v1/refunds/{refund}`.

It is *not* the official `stripe/openapi` document (which is multi-megabyte
and moves with every API release). The shapes are reduced to the fields the
`StripeResponseMapper` contract reads, kept consistent with the recorded,
redacted payloads in `../v1/` and with Stripe's published PaymentIntent and
Refund object documentation for the pinned API version. Constraints the
mapper enforces (id prefixes, non-negative amounts and timestamps, the
`redirect_to_url` next action) are expressed as schema constraints so that
generated valid responses stay within the mapper's accepted domain, while
`additionalProperties` stays open exactly because Stripe adds fields freely.
