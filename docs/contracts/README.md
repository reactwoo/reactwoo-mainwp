# ReactWoo Connect contracts

JSON Schemas (draft 2020-12) for the messages Connect sends between the site, the Support Portal and the gateway on maint. CI (`.github/workflows/contracts.yml`) checks them on every pull request.

| Schema | Contract | Status | Producer → consumer |
|---|---|---|---|
| `site-profile.v1` | C1 site profile | stable | connector → portal |
| `entitlement.v1` | C2 entitlement | stable | portal → bridge gateway |
| `connect-job.v1` | C5 job (Phase 1 public view) | stable | bridge gateway → portal |
| `connect-error.v1` | gateway errors | stable | bridge gateway → portal |
| `proposal.v1` | C3 proposed change | draft | gateway (Phase 4) |
| `approval.v1` | C4 approval | draft | portal → gateway (Phase 4) |
| `job-token.v1` | C5 job token | draft | gateway → site (Phase 4) |
| `result.v1` | C6 result | draft | site → gateway (Phase 4) |
| `rollback.v1` | C7 rollback | draft | portal → gateway (Phase 4) |
| `support-request.v1` | support request | stable | connector / My Account → portal (P2-04) |
| `support-receipt.v1` | support receipt | stable | portal → connector / My Account (P2-04) |
| `diagnostics.v1` | read-only diagnostics | stable | connector → portal → hub, for diagnostics.read (P2-09) |
| `branding.v1` | agency branding | stable | portal → connector (P2-13) |
| `backup-destination.v1` | offsite backup destination | draft | hub → portal → connector (P3-05) |
| `read-model.v1` | maintenance read model | stable | hub → portal, in the signed site status (P2-07) |
| `event.v1` | maintenance event | stable | hub → portal → Flow incident (P2-10) |
| `event-capabilities.v1` | event types the portal files | stable | portal → hub, GET `/hub/events/capabilities`; the hub holds other types (N2) |
| `security-assessment-submission.v1` | native assessment result to Security Core | draft | portal → API (agreed on react-cloud #11) |
| `security-assessment-response.v1` | Security Core's answer to POST /v1/security/assessments | draft | API → portal; API-owned, portal consumer view |
| `security-capabilities.v1` | GET /v1/security/capabilities | draft | API → portal; API-owned, portal consumer view |
| `health.v1` | monitoring health | draft | hub → portal, as `monitoring` in the signed site status (P3-09) |
| `report.v1` | monthly customer report | draft | hub figures (`/report`) + portal → My Account, print page and email (P3-08) |

| `security-native-policy-request.v1` | Opt-in native policy request | draft | portal → connector |
| `security-native-policy-result.v1` | Three-check policy result | draft | connector → portal → Security Core |
| `security-finding.v1` | security finding observation | draft | Security Core → maintenance portal → Flow |
| `security-authority.v1` | security-finding admission authority (MainWP #105, dormant) | draft | portal → Flow fence (no route yet) |

## What CI checks

1. Every schema is valid and marked `x-status: stable` or `draft`.
2. Every schema has at least one example in `examples/<schema>--<label>.json`, and every example validates.
3. The real payloads the PHP code builds during `tests/run.php` are saved (`RW_CONTRACT_OUT`) and must validate. Tests add one with `rw_contract_sample( '<schema>', '<label>', $payload )`.
4. A **stable** schema may not change in a breaking way compared with the base branch. Breaking means: a property removed, a field newly required or no longer required, a type narrowed, an enum value removed, a `const`, pattern or limit changed, or `additionalProperties` closed. Draft schemas may change freely.

## Rules for changing a contract

- Additive changes (a new optional field, a new enum value, a wider type) can go in the same version. **Consumers must ignore unknown fields and treat unknown enum values as "not available"**.
- Anything breaking needs a new file, such as `entitlement.v2.schema.json`. Serve both versions until every consumer has moved over, then retire v1 in a separate PR.
- Maps are JSON objects even when empty (`{}`, never `[]`).
- Times are RFC 3339 in UTC.

Run locally:

```sh
RW_CONTRACT_OUT=/tmp/cs php tests/run.php > /dev/null
python3 scripts/test_contract_check.py
python3 scripts/contract_check.py --samples /tmp/cs --base origin/main
```
