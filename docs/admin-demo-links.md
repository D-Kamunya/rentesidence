# Admin demo links (tracked guided-demo invites)

**What:** an admin-issued, per-prospect link into the read-only guided demo, so we can see whether a
named prospect opened it and went through it. Affiliates have their own tracked path
(`/demo?ref=CODE&lead=ID` → `demo_viewed` on the lead); this is the admin equivalent, keyed on the
prospect instead of an affiliate lead.

**Where:** Admin → Marketing → **Demo Links** (next to Demo Prep). Route `admin.demo_invites.index`.

## Flow
1. Admin enters prospect name (+ optional email/phone/private note) → `DemoInvite::issue()` creates a
   row with a 40-char random token. Link = `/demo/i/{token}` (`demo.invite`).
2. Prospect opens it → `DemoController@enterInvite`:
   - link-preview bots (WhatsApp/Slack/Telegram/crawlers/curl) get a stub page and are NOT counted;
   - otherwise `opened_at` (first), `last_opened_at`, `open_count++`, signs into the demo owner in
     read-only `demo_mode` (same sandbox as `/demo`), session key `demo_invite` = invite id;
   - FIRST open → bell notification + `SendDemoInviteEventMail('opened')` to the issuing admin.
3. Tour passes ~80% → beacon `GET /demo/viewed` → if session has `demo_invite`, sets `completed_at`
   once + bell + `SendDemoInviteEventMail('watched')`. (Invite sessions never touch the
   affiliate-lead path.)
4. Table status: **Not opened → Opened → Watched**, plus **Revoked** / **Expired**.
5. **Revoke** (soft; keeps the history, **Restore** undoes it) and an optional **Valid for N days**
   expiry. Unknown, revoked and expired tokens get a 410 "link no longer active" page
   (`demo.invite-inactive`) — never the open demo. The check runs when a link is OPENED, so a
   visitor already mid-demo is not kicked out (revisit in the demo-deepening sitting).

## Gotchas
- **Preview** button = bare `/demo` (untracked); it signs the admin into the demo owner in that
  browser, so they must Exit and log in again. Opening a prospect's own link while testing counts.
- Bell inner-joins `sender_id`; the notification uses the issuing admin as both receiver and sender.
- "Opened" = loaded by a non-bot client, not proof a human read it.
- Table: `demo_invites` (migration `2026_12_02_000001`). Needs `demo_sandbox_owner_user_id` set
  (`DemoSandboxSeeder`).

Code: `App\Models\DemoInvite`, `Admin\DemoInviteController`, `DemoController@enterInvite/viewed`,
`resources/views/admin/demo-invites/index.blade.php`, `tests/Feature/Demo/DemoInviteTest.php`.
