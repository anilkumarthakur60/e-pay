# Versioning

e-pay follows Semantic Versioning:

- Patch: bug fixes and documentation corrections with no provider contract break.
- Minor: backward-compatible drivers, APIs and capabilities.
- Major: payment state, callback verification, provider identity or stored-data compatibility changes.

A provider may force a patch/minor/major update when it changes a live contract. The `docs/providers/` record and `docs/upgrade.md` will explain migration steps.
