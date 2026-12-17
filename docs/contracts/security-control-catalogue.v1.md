# Security control catalogue v1 (draft)

This catalogue is a proposed product policy, not a certification or complete standards assessment. Only controls with implemented, tested collectors are eligible for reporting. Source revisions and precise standards mappings must be reviewed before publication.

| Control ID | Scope | Detection | Severity policy | Remediation | Verification |
|---|---|---|---|---|---|
| wp.debug_display_policy | WordPress installation | WP_DEBUG and WP_DEBUG_DISPLAY effective policy | Low hardening recommendation; does not prove public error exposure | Disable debug display in public environments; retain protected logging if required | Re-read effective policy; external leakage is a separate control |
| wp.file_edit_policy | WordPress installation | Effective DISALLOW_FILE_EDIT policy | Low hardening recommendation; does not prove unauthorized access | Disable dashboard file editing if compatible with administration workflow | Re-read effective policy |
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

WordPress Hardening (developer.wordpress.org/advanced-administration/security/hardening/) is the initial reference family for native controls. OWASP ASVS and Secure Headers mappings are pending specific requirement and version review; do not advertise coverage percentages until mappings and applicability are independently checked.
