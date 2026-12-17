# Web client API notes

These contracts cover the December 2026 API fixes. Paths are under `/api`.

## Tournaments

`DELETE /tournaments/{id}` permanently removes the tournament.

- Allowed for the organiser or an admin when the tournament is a `draft`, or when nobody other than the organiser has joined.
- If other participants have joined and the tournament is not a draft, the API responds `409` with the message `This tournament has other participants. Cancel it instead of deleting it.`
- That `409` includes `data.participants` (id, name, avatar, is_waiting), `data.current_participants`, and `data.other_participants_count`. Those three describe the same people. `other_participants_count` excludes the organiser.
- List and detail responses include the same `participants` array and counts. Do not treat a missing list as zero when `current_participants` is set.
- Anyone else receives `403`.

`POST /tournaments/{id}/cancel` keeps the record and is the action to use once other people have joined.

- Body: `{ "reason": "optional text" }`.
- Sets `status` to `cancelled`, stores `cancellation_reason` and `cancelled_at`, and turns registration off.
- Notifies registered participants other than the organiser.
- Only the organiser or an admin may cancel. A second cancel returns `422`.

`POST /tournaments` accepts the API field names and the names the create form sends: `title` or `name`, `sport` (game type name or id) or `game_type_id`, `start_date` / `starts_at`, `end_date` / `ends_at`, `registrationDeadline` / `registration_deadline`, and `skill_level` as `1`–`4` or `beginner`, `intermediate`, `advanced`, `expert`. Invalid payloads return `422`.

`POST /registration/register` for an email account returns `201` with `data.token` null and `data.requires_verification` true. No access token is issued until the address is verified. `POST /login` for that account returns `403` until then. An existing session is not rejected just because `email_verified_at` is null, so people who already signed in, including after an email change, are not locked out. Changing the profile email clears verification and sends a verification email; the next login requires that email.

`GET /tournaments/{id}/matches` returns that tournament's matches. `GET /tournaments/{id}` still includes them.

There is no separate refresh-token grant. `POST /auth/refresh` is not implemented. Access tokens are personal access tokens; sign in again when one expires.

`GET /user` is the current user, the same response as `GET /me`.

`GET /games` is the legacy games catalog. Upcoming games and events are `GET /events` and `GET /dashboard/upcoming-games`.

## Sessions

`POST /logout` revokes only the access token for the current device. Other sessions stay signed in. A normal logout uses this route.

`POST /logout/others` requires authentication and revokes every access token except the one making the request. The current device stays signed in.

`POST /logout/all` revokes every access token for the user.

`POST /profile/password` expects `password`, `password_confirmation`, and `logout_other_sessions`. Send `logout_other_sessions: false` to keep the other sessions. The default revokes every session except the current one. The API does not read `revoke_other_sessions`.

`PUT /tournaments/{id}` is allowed for the organiser while the tournament is not `cancelled`, `completed`, or `rejected`. `can_edit` uses the same rule. The sport cannot be changed, and the entry fee cannot be raised, after someone else has registered. `max_participants` cannot be set below the number of confirmed registrations. A material change to a published tournament (name, place, times, fee, capacity, skill level, or format) notifies the other registered participants.

`POST /reset-password` always revokes every session. There is no flag to keep one.

Deleting the account revokes every access token before the user row is removed. Setting the account inactive does the same.

Browser requests are accepted from `https://matchgrinder.com`, `https://www.matchgrinder.com`, and local development origins (`localhost` ports 3000, 5173, 4173, and 8080), plus Expo and private-network app origins. Requests with no `Origin` header, including the mobile app, still receive `Access-Control-Allow-Origin: *`. Other website origins are not reflected.
