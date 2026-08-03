# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `validate-webhook.php` | Exact-body signature validation, type recognition and safe mapping | No |

Run from the package directory after `composer install`:

```bash
php examples/validate-webhook.php
```

The script uses the redacted fixture and a test-only `whsec_*` value. Production
code must read the raw HTTP body, `Stripe-Signature`, and webhook secret from
the request and secret storage respectively.
