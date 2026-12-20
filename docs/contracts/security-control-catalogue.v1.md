# Security control catalogue v1 (draft)

This catalogue is a proposed product policy, not a certification or complete standards assessment. Only controls with implemented, tested collectors are eligible for reporting. Source revisions and precise standards mappings must be reviewed before publication.

| Control ID | Scope | Detection | Severity policy | Remediation | Verification |
|---|---|---|---|---|---|
| wp.debug_display_policy | WordPress installation | WP_DEBUG and WP_DEBUG_DISPLAY configuration policy | Low hardening recommendation; does not prove public error exposure | Disable debug display in public environments; retain protected logging if required | Re-read effective policy; external leakage is a separate control |
| wp.file_edit_policy | WordPress installation | DISALLOW_FILE_EDIT configuration flag (not an effective capability audit) | Low hardening recommendation; does not prove unauthorized access | Disable dashboard file editing if compatible with administration workflow | Re-read effective policy |
| wp.admin_https_policy | WordPress installation | Effective force_ssl_admin() setting | Low hardening recommendation if not forced; a reverse proxy may enforce HTTPS independently | Review the HTTPS/proxy setup before enabling admin SSL enforcement | Re-read policy; external TLS and redirect behavior require separate verification |
| wp.component_advisory | One installed component and one canonical advisory | Existing MainWP inventory and affected-version matcher (PR #65); exact applicability and source freshness required | Risk classification from confirmed applicability, severity and exploit intelligence; unknown is not safe | Update to verified fixed version or assess replacement/mitigation | Fresh same-component inventory and applicable advisory evidence; removal must be positively verified |
 
## Contract semantics

- A finding is scoped to the authenticated portal installation and managed site, never an arbitrary caller-supplied site ID. If multiple portals are supported the tenant namespace must be included in persistence keys; numeric site IDs are only unique within a portal.
- Configuration finding IDs are stable control IDs for singleton installation checks. Advisory finding IDs must be stable across observed versions and scanner reruns; derive from normalized component identity and canonical advisory identity, not titles, scores or timestamps. Alias merging and migration from PR #65 IDs require explicit review.
- Observation timestamps are UTC, evidence must be newer than the last accepted observation and not expired. The consumer must enforce chronological and freshness rules in addition to JSON Schema.
- State fail is actionable only after applicable evidence is validated. Pass does not automatically close a finding: verify the matching control/component and require positive evidence. Missing inventory, absent feed records, partial scans, expired data, not_applicable and unknown are not proof of resolution.
- Preserve original observation time and source revision for cached feed evidence; a fresh scan timestamp must not disguise stale intelligence.
- Separate security observation from workflow and commercial status; Flow owns remediation work, Portal owns coverage and approval. A finding may reopen without creating a duplicate task.
- P0 test data is synthetic only. No routes, deployment or scanner activation are implied.

## Standards references for review

Candidate mapping revision **iso-annex-a.2022.v1-draft**. ISO/IEC 27001:2022 defines organizational ISMS requirements; ISO/IEC 27002:2022 provides guidance for information security controls. These mappings identify relevant technical evidence, never a full-control pass or certification. Source: [ISO/IEC 27001:2022](https://www.iso.org/standard/27001), [ISO/IEC 27002:2022](https://www.iso.org/standard/75652.html). Review against authorized copies of the standards before publishing.

| ReactWoo control | Candidate Annex A reference | What this observation cannot establish |
|---|---|---|
| wp.debug_display_policy | A.8.9 | Public error or secret disclosure, full configuration management |
| wp.file_edit_policy | A.8.9 | Actual user permissions, custom capabilities, file-system access |
| wp.admin_https_policy | A.8.24 | Valid TLS, transport security or organizational cryptography policy |
| wp.component_advisory | A.8.8 | Full vulnerability inventory, remediation governance, all software/hosting exposure |

WordPress technical references: [Hardening WordPress](https://developer.wordpress.org/advanced-administration/security/hardening/), [force_ssl_admin](https://developer.wordpress.org/reference/functions/force_ssl_admin/), [get_plugins](https://developer.wordpress.org/reference/functions/get_plugins/), [wp_get_themes](https://developer.wordpress.org/reference/functions/wp_get_themes/). OWASP ASVS 5.0 and Secure Headers requirement-level mappings remain pending; do not claim a coverage percentage. The new HTTPS policy is local draft evidence only; Flow remediation and the shared finding adapter have not yet been extended for it.

No aggregate ISO pass, score, or conformance flag may be derived from these checks. Untested controls, unavailable telemetry, unknown or manual-required checks must be listed separately.
