# First implementation decisions

- Use a private custom post type and a complete versioned configuration in a single post-meta field. Keep draft/publish in the post status and pause in configuration.
- The first campaign panel uses a dedicated save handler, native WordPress rich-text editor, and a small paginated list. This lets validation finish before publishing and blocks alternate native post writes. Native list integration and trash/restore are future work.
- Validate capabilities and nonces before admin mutations. Acquire a scoped database lock and reject stale configuration revisions. Update the configuration before a draft becomes public, and remove a published campaign from selection before drafting it.
- The public HTML carries a static loader. One anonymous same-origin request resolves one complete campaign using current server time and deterministic ordering. Advisory cache headers, per-request tokens, and a hard client expiry address stale responses. One database statement reads each campaign's published status and configuration together. The first version uses no extra configuration cache.
- Session dismissal depends on site, campaign and display revision. Reprioritizing or recoloring keeps the current display revision. Message and button edits increment it.
