# Domain 8 — Email, Storage & Collaboration

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Messaging, file storage and social/team surfaces. The platform already ships most of
this; the domain doc records ownership and boundaries.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `conversations`, `conversation_user` | Chat conversations and membership |
| `messages`, `message_reactions` | Messages and reactions |
| `suite_attachments` | Subject-keyed file storage `(workspace_id, subject_type, subject_id)` |
| `moments` | Social posts surface |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `collab_folders` | Workspace file tree | `workspace_id`, `parent_id` (self), `name`, `created_by_member_id` |
| `collab_folder_files` | File entries pointing at attachments | `folder_id`, `attachment_id`, `name` |
| `collab_shares` | Share grants per folder/file | `subject_type`, `subject_id`, `grantee_member_id`/`grantee_team_id`, `mode` (view|edit) |
| `collab_docs` | Lightweight collaborative documents | `workspace_id`, `title`, `content`, `updated_by_member_id` |

## 4. Rules

- `suite_attachments` stays the only file store; folders organize references, they do not
  duplicate blobs (duplication watchlist).
- Chat stays consumer-grade; workspace-scoped team channels route through the same
  tables with workspace membership checks.
