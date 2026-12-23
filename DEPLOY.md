# Deploying ZENOO on Coolify

One Docker image (nginx, PHP-FPM and the
email worker, run by supervisord) built from the `Dockerfile`, plus a MySQL 8 database.
On every start the container waits for the database and runs the migrations, so a deploy
needs no manual steps.

## 1. Create the resources

1. **Database:** in Coolify, add a **MySQL 8** resource. Note its internal URL, user and password.
2. **Application:** add this GitHub repository with the **Dockerfile** build pack (not Docker Compose). The port is **80**.
3. **Daily coach check-ins:** in Coolify, add a scheduled task on the app:
   command `php bin/console app:coach:followups`, frequency `0 9 * * *` (09:00 every day). It emails
   the check-ins the coach planned once they're due. `--dry-run` lists them without sending.
   Add a task `php bin/console app:emails:series`, frequency `0 10 * * *`, for the plan email
   series (day 3, 7, 14) to opted-in pet parents. `SITE_EMAIL_SERIES_LOCALES` (default `lt,uk,pl`)
   says which languages the site emails itself; add `en` once the English Klaviyo quiz flow is off.
   Ukrainian and Polish have no Klaviyo account, so they go by SMTP: set `MAILER_DSN`.
   Add a second task `php bin/console app:catalogue:sync`, frequency `30 5 * * *`, to copy the
   store's products and prices every morning (or press Sync in Admin → Store catalogue). Optional
   variables: `SHOPIFY_STORE_URL` (default `https://zenoo.lt`), `PLAN_DAILY_BUDGET` (default 4,
   euros a day) and `SHOPIFY_STARTER_CODE` (a Shopify discount code added to the starter cart).
   `METHOD_REVIEWED_BY` (optional) names the vet who reviewed the Bowl Score method on
   /how-the-bowl-score-works.
   Measurement (optional): `TRACKING_GA4_ID` (G-…) and `TRACKING_META_PIXEL_ID` turn on the cookie
   banner and the tags; without them only the first-party funnel counts run.
   Before changing the coach's prompt or model, run `php bin/console app:coach:eval` in the app's
   terminal (it calls the real model, a few cents per run).
4. **Persistent storage:** mount a volume at `/var/www/html/public/uploads` so profile
   photos, dog photos and chat attachments survive deploys. Chat attachments are under
   `uploads/private/`, which nginx refuses to serve directly (the app serves them to their owner).

## 2. Environment variables

| Variable | Value |
|---|---|
| `APP_ENV` | `prod` |
| `APP_SECRET` | A long random string, e.g. `openssl rand -hex 32`. **Required.** |
| `APP_URL` | This deployment's URL, e.g. `https://account.myzenoo.com`. **Required.** Used in email links and Stripe redirects. |
| `DATABASE_URL` | `mysql://USER:PASSWORD@HOST:3306/zenoo?serverVersion=8.0.32&charset=utf8mb4` **Required.** |
| `MAILER_DSN` | Amazon SES, e.g. `ses+api://ACCESS_KEY:SECRET_KEY@default?region=eu-west-1`. Empty means emails are discarded. |
| `MAIL_FROM_EMAIL` | A sender verified in SES, e.g. `noreply@myzenoo.com`. |
| `STRIPE_SECRET_KEY` | `sk_test_...` for the test product. Switch to `sk_live_...` only for real sales. |
| `STRIPE_WEBHOOK_SECRET` | `whsec_...` from step 3. Checkout stays off until both Stripe values are set. |
| `ANTHROPIC_API_KEY` | From the Claude Console (**API keys**). Switches on the Chat tab. Empty means the chat is off. |
| `ANTHROPIC_MODEL` | Optional. Defaults to `claude-haiku-5-5`. |
| `CHAT_DAILY_LIMIT` | Optional. Messages per pet parent per day, default `60`. |
| `ELEVENLABS_API_KEY` | Optional, secret (untick Buildtime). An ElevenLabs API key with **Text to Speech** access. Switches on "Generate with ElevenLabs" in the Course studio for the Listen screens' audio. |
| `ELEVENLABS_VOICE_ID` | The ElevenLabs voice for every language (Voices → the voice → copy its ID), e.g. a clone of Agota's voice made with her consent. `ELEVENLABS_VOICE_ID_EN`, `_LT`, `_UK`, `_PL` optionally use another voice for one language. |
| `ELEVENLABS_MODEL` | Optional, default `eleven_v3` (speaks English, Lithuanian, Ukrainian and Polish). `eleven_multilingual_v2` has no Lithuanian. |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | From Cloudflare Turnstile. Empty switches the sign-up captcha off. |
| `QUIZ_SEND_TO_KLAVIYO` | Defaults to `true`: finished quizzes go to the **live** Klaviyo flow and email the pet parent. Set `false` for a staging copy. |
| `KLAVIYO_COMPANY_ID`, `KLAVIYO_LIST_ID` | Default to the EN account (`SVCcfJ`, list `Xubzza`). |
| `KLAVIYO_LT_COMPANY_ID`, `KLAVIYO_LT_LIST_ID` | Optional: the zenoo.lt Klaviyo account and list for the Lithuanian quiz. Empty means Lithuanian quiz results aren't sent to Klaviyo. |
| `KLAVIYO_PRIVATE_KEY` | Optional, secret (untick Buildtime). A Klaviyo private key with only "Profiles: Full access". When set, each quiz-taker's personal dashboard link is written to their Klaviyo profile as `dashboard_link`, for a button in the quiz flow's email: `{{ person\|lookup:'dashboard_link' }}`. `KLAVIYO_LT_PRIVATE_KEY` is the same for a separate Lithuanian account. With **Subscriptions** and **Lists: Full access** too, the app's "tips and offers" choice (quiz tick, account toggle, unsubscribe link) becomes email-marketing consent in Klaviyo, which the marketing flow "ZENOO · Plan series" needs. |
| `QUIZ_SITE_CONFIRM_EMAIL` | Default `true`: the site also sends its own confirmation email. Set `false` once the Klaviyo email has the button, so people get one email instead of two (the site email is then only sent if Klaviyo can't be reached). |
| `EMAIL_DELIVERY` | `auto` (default): site emails go through Klaviyo flows when `MAILER_DSN` isn't set and `KLAVIYO_PRIVATE_KEY` is (the key then also needs **Events: Full access**), otherwise through `MAILER_DSN`. Force with `smtp` or `klaviyo`. See "Site emails through Klaviyo" below. |
| `SUBSCRIPTION_TAX_RATE_ID` / `STRIPE_AUTOMATIC_TAX` | Optional. `SUBSCRIPTION_PRICE_EUR` is the final price, VAT included (Stripe never adds tax on top). To show the VAT on Stripe's receipts: a Stripe Tax Rate id (e.g. "PVM 21 %", inclusive) in `SUBSCRIPTION_TAX_RATE_ID`, or `STRIPE_AUTOMATIC_TAX=1` once Stripe Tax is set up (VAT by the customer's country). |
| `TRACKING_CONTENTSQUARE_ID` | Optional. The Contentsquare tag ID (default `e2debb6f29d78`); `off` switches Contentsquare off. It loads only after analytics consent in the cookie banner. |
| `APP_URL_EN` | Optional, e.g. `https://app.zenoo.com`. The English address: it opens in English (any .lt address opens in Lithuanian), and members whose language is English, Ukrainian or Polish get links to it in their emails. Add the domain in Coolify (Domains) and point its DNS at the server first. |
| `SHOP_VISIBLE` | Optional. `1` shows the app's own shop (/shop, the Shop links). Unset or `0`: hidden, and /shop sends visitors to the home page. Checkout's return page and the lesson unlock on /courses work either way. |
| `SUBSCRIPTION_COUPON_ID` | Optional. A Stripe coupon (duration "once") for an intro deal instead of the free month, e.g. €10 off €19.99 → €9.99 for the first month. While set: a first plan starts at once with the coupon (no free month, no promotion-code box), returning members pay the full price, and every page shows the price worked out from the coupon (read from Stripe, cached 1 hour). Remove it to go back to the free month. |
| `SUBSCRIPTION_COUPON_ID_USD` | Optional. The same deal for dollar checkouts (`?usd`): a separate coupon made in **US dollars** (e.g. $10 off once). Stripe won't put a euro coupon on a dollar checkout, even one with a dollar amount added. Without it, dollar visitors see and pay the full price. |
| `FREE_TRIAL_HOSTS` | Optional. Addresses (comma-separated, e.g. `app.myzenoo.com`) where a first plan starts with a free trial instead of the coupon deal, then the full price. A link overrides it either way (below). |
| `FREE_TRIAL_DAYS` | Optional. How long that free trial is, in days. Default `7`. |

**Choosing the offer by link (no redeploy).** Add `offer=` to any link: `?offer=deal` gives the coupon deal (e.g. €9.99 the first month, then €19.99), `?offer=trial` the free trial (`FREE_TRIAL_DAYS`, then €19.99), `?offer=30d` (for influencers) 30 free days, then €9.99 every month (no Stripe setup; `Subscriptions::PARTNER_*`), `?offer=default` goes back to the address's own offer. It is kept in the visitor's browser for 90 days (cookie `zn_offer`) and goes with `?usd`: `https://app.myzenoo.com/quiz/?usd&offer=trial`.
| `SUBSCRIPTION_PRICE_ID_USD` | Optional. A US-dollar Stripe Price (monthly, "inclusive", on the same product). Euros are the default on every address; a link with `?usd` (or `?currency=usd`), e.g. `https://app.myzenoo.com/quiz/?usd`, switches to dollars for 90 days and `?eur` switches back. Without it, dollar checkouts use an inline monthly price of `SUBSCRIPTION_PRICE_USD` on the euro price's product. |
| `SUBSCRIPTION_PRICE_USD` | Optional, default `9.99`. The dollar price shown and charged (when no `SUBSCRIPTION_PRICE_ID_USD` is set). Like the euro price it is the final price, any tax included. |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | `ADMIN_EMAIL` is the **owner**: an admin who can also make other accounts admins (or take it away) under Admin → Pet parents. Every deploy gives that account the owner role; other admins can't edit or delete admin accounts. Keep `ADMIN_EMAIL` set. `ADMIN_PASSWORD` is only used to create the account on the first deploy (an existing account's password is never changed), so remove it afterwards. |
| `SESSION_DSN` | Optional, e.g. `redis://...`. The default keeps sessions in files inside the container, so a redeploy logs everyone out. |

## 3. Stripe webhook

In the Stripe dashboard (test mode first): **Developers → Webhooks → Add endpoint**

- URL: `https://YOUR-APP-URL/webhook/stripe`
- Events: `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `charge.refunded`
- Copy the signing secret (`whsec_...`) into `STRIPE_WEBHOOK_SECRET` and redeploy.

Test it: log in, open **Shop → ZENOO Test Product → Buy now**, and pay with
`4242 4242 4242 4242`. The order appears under **My account → My orders** and in
**Admin → Purchases**. A refund in Stripe marks it refunded.

## 4. Amazon SES

Verify the `myzenoo.com` domain (or the sender address) in SES, in the same region as the
DSN. While SES is in sandbox mode it only delivers to verified addresses, so request
production access before real pet parents sign up.

## 5. After the first deploy

- Log in at `/login` with `ADMIN_EMAIL`, then remove `ADMIN_PASSWORD` from Coolify (keep `ADMIN_EMAIL`: it says who the owner is).
- Check `/health` returns `{"status":"ok"}`.
- The 30-lesson course (English, Lithuanian, Ukrainian, Polish) is loaded automatically as drafts;
  a language added later is loaded on the next deploy. Publish each course in Admin → Course studio
  once the vet review (and, for Ukrainian and Polish, a native speaker's read) is done.
- `docker exec <container> check-messenger.sh` shows whether the email worker is running.

## Troubleshooting

- **Container exits with "APP_SECRET is empty" (or DATABASE_URL or APP_URL):** set the variable in Coolify.
- **"table already exists" on start:** see the comments in `docker/docker-entrypoint.sh`.
  Set `RUN_MIGRATIONS=false`, then reconcile with `doctrine:migrations:version --add --all`.
- **Emails don't arrive:** check `MAILER_DSN`, then the worker (`supervisorctl status messenger-consume`)
  and failed messages (`php bin/console messenger:failed:show`).
- **Buy now says payments are switched off:** one of the two Stripe variables is empty.


## Site emails through Klaviyo

With `EMAIL_DELIVERY=klaviyo` (or `auto` and no `MAILER_DSN`), the site sends no email itself. Each
email becomes a Klaviyo event on the person's profile, and one Klaviyo flow per event sends it.
Build each flow as: trigger = the metric below, **mark it Transactional** (and get it approved, so
it reaches people who aren't subscribed to marketing), **Smart Sending off**, no delay. Every event
also has `subject` (already translated), `first_name`, `locale` (`en`, `lt`, `uk`, `pl`) and
`site_url`, plus the **whole text of the email, already translated**, as `copy_*` properties
(`copy_heading`, `copy_intro`, `copy_button`, `copy_note`, …). So one template per flow works in
every language, with no conditional splits. Each file in `docs/klaviyo/` is a whole email in the
"ZENOO Email Template" style (green header, white body, green footer, the same look as the site's own
emails): in Klaviyo, create a template with the **HTML editor**, paste the matching file (`quiz.html`,
`welcome.html`, `reset.html`, `login.html`, `changed.html`, `order.html`, `followup.html`, `plan.html`,
`series.html`) and set the subject line to `{{ event.subject }}`. The files are built by
`python3 docs/klaviyo/build.py`; change that script, not the HTML.

| Metric (flow trigger) | When | Properties for the email (`{{ event.name }}`) |
|---|---|---|
| ZENOO Welcome | Account created on the site | `dashboard_url`, `quiz_url`, `courses_url` |
| ZENOO Password Reset | "Forgot password" | `reset_link` (button; valid 1 hour) |
| ZENOO Login Link | "Email me a login link" | `login_link` (button), `expires_in_minutes` |
| ZENOO Password Changed | Password changed | `account_url`, `forgot_password_url` |
| ZENOO Order Confirmation | Payment received | `order_id`, `product_name`, `amount`, `discount`, `currency`, `order_date`, `order_url`, `test_order` |
| ZENOO Quiz Confirmation | Quiz finished, when the link isn't already in the quiz flow (Lithuanian, Ukrainian or Polish quiz, or `QUIZ_SITE_CONFIRM_EMAIL=true`) | `confirm_link` (button), `dog_name`, `bowl_score` |
| ZENOO Coach Check-in | A check-in the coach planned is due (`app:coach:followups`, daily) | `question` (in the pet parent's language), `chat_url` (button), `off_url` (switch them off), `dog_name` |
| ZENOO Plan | Right after a quiz account is confirmed, in the languages of `SITE_EMAIL_SERIES_LOCALES` (default lt,uk,pl) | `fix_1`, `fix_2`, `plan_food`, `plan_meals`, `zenoo_*`, `dashboard_url`, `plan_url` (template `docs/klaviyo/plan.html`) |
| ZENOO Plan Series | Day 3, 7 and 14, opted-in pet parents only (`app:emails:series`, daily) | `day`, `button_url`, `off_url` (unsubscribe), `copy_*` (template `docs/klaviyo/series.html`) |

To make every metric appear in Klaviyo before building its flow (a metric only exists after its
first event), run in Coolify's terminal: `php bin/console app:klaviyo:sample-events you@example.com`
(add `--lang=lt`, `--lang=uk` or `--lang=pl` for samples in that language). The links in sample events only open the site.

The English quiz's link is on the profile instead (`{{ person|lookup:'dashboard_link' }}` in the
"Dog Quiz Flow", after a 5-minute delay). Set `QUIZ_SITE_CONFIRM_EMAIL=false` once that button is
in, so English quiz-takers don't also get "ZENOO Quiz Confirmation".
