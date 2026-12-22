# Backend scaffold

The backend scaffold now uses MySQL for client script storage.

- create script
- list scripts
- add/remove whitelist and blacklist patterns
- update greylist days (mail older than that is deleted; 0, the default, turns it off)
- schedule pending sync
- cancel pending sync
- run pending syncs
- dispatch signed webhooks with delivery feedback

## Database migration

Apply [sql/migrations/004_create_client_scripts.sql](../../sql/migrations/004_create_client_scripts.sql) to enable the MySQL-backed storage layer.

The new table stores:

- script metadata
- whitelist and blacklist lists as JSON
- sync state and the latest webhook result
- the live-by-default `dry_run` flag used internally by the agent

## Delivery and signing keys

Syncs are sent over HTTPS only. "Run cycle" sends a signed `run_cycle` request to the user's agent; no mail cycle runs on this server. A key rotation first sends each configured agent the new public key, signed with the old private key. The cron keeps the old key unless at least one configured agent accepted the new one; a manual rotation goes through and reports the agents that need a new download.

## Delivery feedback

When a change is saved, the backend now attempts to deliver the update to the client immediately. The response is stored on the script so the UI can show whether the client accepted the update or whether the user should retry or contact support.
