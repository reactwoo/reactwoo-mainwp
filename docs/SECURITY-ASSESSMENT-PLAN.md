# Maintenance security assessment
Tracking: #67. Coordinate with the Security Core and Flow owners.
Existing building blocks: RW_Connector_Security_Scan starts an optional Wordfence scan; RW_Maint_Observation_Sources imports Wordfence and checks TLS/domain expiry; RW_Hub_Events already files incidents through RWF_Intake::create_item with dedupe. Keep them compatible.
## P0/P1
Use read-only native PHP checks in the existing connector; no additional plugin, shell execution or direct feed calls. First checks: debug display when debugging is active and file editing policy; distinguish hardening recommendations from vulnerabilities. Then bounded core/plugin/theme/PHP inventory, multisite scope and version provenance. Do not send usernames, raw files, secrets, or environment dumps.
## P2/P3
Reuse existing signed Connect routes, outbox, site mapping and entitlement. Security Core provides normalized, timestamped findings. Agree a versioned contract before registering a route; do not repurpose maint.event/v1 silently. Persist site-scoped identity and occurrence history; route validated findings to Flow through trusted internal intake. Repeated scans update the same finding; stale/unknown does not resolve it. Portal owns customer-visible status, plan coverage, support allowance, itemized offers/purchase and explicit approval. No automatic charges; routine covered updates bypass quotes.
Show plain-language risk, recommended action, coverage/cost, progress and verification date. Technical evidence available to authorized users only. No standards certification claim. External checks run centrally with approved target scope.
## Foundation
Pure policy checks only; not wired into connector, transport or UI yet. Tests use synthetic inputs. Future production changes need staging, authorization, backup and regression testing. No release/tag.
