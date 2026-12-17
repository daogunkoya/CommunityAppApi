# Web client API notes

These contracts cover the December 2026 API fixes. Paths are under `/api`.

## Tournaments

`DELETE /tournaments/{id}` permanently removes the tournament.

- Allowed for the organiser or an admin when the tournament is a `draft`, or when nobody other than the organiser has joined.
- If other participants have joined and the tournament is not a draft, the API responds `409` with the message `This tournament has other participants. Cancel it instead of deleting it.`
- Anyone else receives `403`.

`POST /tournaments/{id}/cancel` keeps the record and is the action to use once other people have joined.

- Body: `{ "reason": "optional text" }`.
- Sets `status` to `cancelled`, stores `cancellation_reason` and `cancelled_at`, and turns registration off.
- Notifies registered participants other than the organiser.
- Only the organiser or an admin may cancel. A second cancel returns `422`.

`POST /tournaments` accepts the API field names and the names the create form sends: `title` or `name`, `sport` (game type name or id) or `game_type_id`, `start_date` / `starts_at`, `end_date` / `ends_at`, `registrationDeadline` / `registration_deadline`, and `skill_level` as `1`–`4` or `beginner`, `intermediate`, `advanced`, `expert`. Invalid payloads return `422`.

`GET /tournaments/{id}/matches` returns that tournament's matches. `GET /tournaments/{id}` still includes them.

There is no separate refresh-token grant. `POST /auth/refresh` is not implemented. Access tokens are personal access tokens; sign in again when one expires.

`GET /user` is the current user, the same response as `GET /me`.

`GET /games` is the legacy games catalog. Upcoming games and events are `GET /events` and `GET /dashboard/upcoming-games`.

## Sessions

`POST /logout` revokes only the access token for the current device. Other sessions stay signed in.

`POST /logout/all` revokes every access token for the user.

`POST /profile/password` revokes every session except the current one. Send `logout_other_sessions: false` to keep the other sessions.

`POST /reset-password` revokes every session.

Deleting the account, or setting the account inactive, revokes every session.
