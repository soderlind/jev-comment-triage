=== Jev Comment Triage ===
Contributors: PerS
Requires at least: 6.8
Tested up to: 6.7
Requires PHP: 8.3
Stable tag: 2.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Tags: comments, moderation, spam, bbpress, anti-spam

Asynchronous AI comment moderation powered by TypeSafe's Jev model — relevance, spam, and abuse checks that act only on confident answers and keep comment submission fast.

== Description ==

Jev Comment Triage auto-moderates WordPress comments using [TypeSafe](https://docs.typesafe.ai/introduction)'s **Jev** model, via the **AI Provider for Jev** plugin. For every comment Jev answers three independent questions in the context of its post: how it relates to the post (on-topic, off-topic, or unclear), whether it is spam, and whether it is abusive. Only confident answers lead to an automatic action; everything else is held for a person.

The Jev call runs **asynchronously**, off the comment-submit request, so commenting stays fast even though moderation calls a remote API. The plugin respects WordPress's own moderation: it only ever downgrades a comment to spam or hold, never publishing past the site's policy.

= Highlights =

* Fast submit — comments are held pending instantly with no API call on the request.
* Batched background drain (WP-Cron): comments on the same post share one Jev request (up to 20 per request).
* Separate relevance, spam, and abuse judgments, so an abusive comment about the post is held instead of published, and threats are not hidden in the spam folder.
* Thresholds that rise with the cost of a wrong action, all adjustable with one filter.
* Optional spam-verdict cache (shadow mode by default) and optional short-comment rule to skip calls when the answer is known.
* Respects WordPress moderation, the comment blocklist, and trusted users; skips pingbacks and trackbacks.
* Self-healing per-comment retry on API errors; nothing is publicly visible before triage.
* Answers and decision shown in a "Jev" column on the Comments screen.
* Moderators can preview Jev's assessment and suggested outcome for existing approved or held comments without changing their status.
* Edited comments are triaged again; an edit never publishes a held comment.
* bbPress support: new and edited forum topics and replies are triaged the same way, using bbPress's own moderation functions.

= Privacy =

Comment, topic, or reply text and the related post, forum, or topic title and content — and, unless disabled with the `jct_include_author_details` filter, the author name, email, and URL — are sent to the TypeSafe (Jev) service. The spam cache stores only a salted hash of the comment and its author details, plus two probabilities. The plugin registers a suggested privacy-policy snippet under Settings → Privacy.

= Hooks =

* `jct_thresholds` (filter) — decision thresholds `spam` (0.90), `abusive` (0.50), `relevance` (0.80), and `clean` (0.20), merged over the defaults.
* `jct_batch_size` (filter) — comments processed per drain tick (default 20).
* `jct_comments_per_request` (filter) — comments on the same post sent in one Jev request (default 20).
* `jct_spam_cache` (filter) — return true to skip Jev for cached spam texts (default false, shadow mode).
* `jct_min_words` (filter) — hold link-free comments with fewer words without calling Jev (default 0, off).
* `jct_include_author_details` (filter) — whether to send author PII (default true).
* `jct_triaged` (action) — fires after a comment decision with the comment ID, assessment, and decision.
* `jct_triaged_forum_post` (action) — fires after a bbPress decision with the post ID, assessment, decision, and type (`topic` or `reply`).

== Installation ==

1. Install and activate the **AI Provider for Jev** plugin, and configure it with a TypeSafe API key.
2. Upload the `jev-comment-triage` folder to `/wp-content/plugins/`, or install it from the Plugins screen.
3. Activate **Jev Comment Triage**.

On low-traffic sites, run a real system cron for `wp-cron.php` so the background drain processes comments promptly.

== Frequently Asked Questions ==

= Does it require another plugin? =

Yes. It depends on the **AI Provider for Jev** plugin (declared via the `Requires Plugins` header), which must be configured with a TypeSafe API key.

= Will it override my moderation settings? =

No. It remembers WordPress's own decision and only downgrades to spam or hold. Clean comments are published only if the site would have approved them anyway.

= Does it work with Akismet? =

Yes. Jev checks comments for spam first, and Akismet checks the ones Jev did not mark as spam, using the visitor details kept from the submit request. If Akismet says spam, the comment is marked as spam. Return false from the `jct_akismet_after_jev` filter to let Akismet check every comment on submit instead.

= What happens if the API is unavailable? =

The comment stays pending (never auto-published) and is retried on later drain ticks; after a few failed attempts it is left held for a human.

== Changelog ==

= 2.5.0 =
* With Akismet active, Jev now checks comments for spam first and Akismet checks the ones Jev did not mark as spam, using the visitor details kept from the submit request. Akismet's spam verdict wins. If Akismet cannot answer or is no longer active, a comment Jev would approve is held. Opt out with the `jct_akismet_after_jev` filter.
* The Jev column shows "spam (Akismet)" when Akismet decided.

= 2.4.2 =
* Moderators can choose Analyze with Jev on an approved or held comment. Jev's scores appear in the comment's Jev column without reloading the page. Nothing is saved, and the comment's status does not change.
* Fixed: the AI plugin's "Analyze Sentiment" failed on WordPress 7.2 because its ability had no category; it works again.

= 2.4.1 =
* Items Jev failed on three times now show "Jev failed after 3 attempts" in the Jev column, and moderators can send held items back to Jev with a Retry Jev row or bulk action.
* The drain lock is now atomic, so only one drain runs per site at a time. A drain starts no new chunk when its lock is close to expiring.
* A Jev answer that arrives after a moderator has already decided on the item is discarded instead of overriding that decision.
* Documentation: the README and tutorial now define triage and cover bbPress and edit re-triage.

= 2.4.0 =
* bbPress support: new and edited forum topics and replies are triaged like comments. Topics are judged against their forum, replies against their topic. Forum moderators are not triaged. A Jev column shows results on the Topics and Replies screens.
* Edited comments are triaged again when their text changes. An edit never publishes a held comment.
* Added the `jct_triaged_forum_post` action.
* Added a Jev vs Akismet benchmark under `benchmark/`.
* Added a Playwright acceptance test suite and updated the architecture docs and diagrams.

= 2.3.0 =
* Jev now replaces the AI plugin's Comment Moderation experiment for regular comments it holds on submit: they are filtered out of `wpai_comment_moderation_comment_types`, so `ai/comment-analysis` is not called and the experiment no longer changes their status. Direct `wp_insert_comment()` calls stay with the AI plugin. Opt out with the `jct_override_ai_moderation` filter.
* Added `bin/compare.php`, a head-to-head benchmark of Jev against the AI plugin's `ai/comment-analysis` on the same fixtures. Results are in the README: Jev 60/60 vs OpenAI 24/60, about 165x faster per comment. Fixtures moved to `bin/fixtures.php`, shared with `bin/benchmark.php`.
* Added a Jev tutorial, a Jev explainer, and a docs index under `docs/`.

= 2.2.0 =
* The PHP namespace is now `Soderlind\Plugin\JevCommentTriage`. Hooks, filters, options, and comment meta are unchanged; only code calling the plugin's namespaced functions directly is affected.
* The entry point is now a composition root, with the runtime code split into focused modules under `includes/`.
* The Jev assessment logic is encapsulated in an `Assessment` class with a single `assess()` entry point and an injectable provider adapter.
* Added a WordPress Coding Standards setup: `phpcs.xml.dist` (short arrays allowed) plus `composer lint` and `composer lint:fix`.
* Added `GLOSSARY.md`, defining the domain term "Assessment".
* The README now links the required AI Provider for Jev dependency.

= 2.1.0 =
* Self-updates from GitHub releases, checked every 6 hours.
* GitHub Actions build and attach the release zip, and run the test suite on PHP 8.3 and 8.4.
* The release zip ships only runtime files.
* Added WordPress.org plugin banners and icons.

= 2.0.0 =
* Breaking: `jct_thresholds` now uses `spam`, `abusive`, `relevance`, and `clean`. The `spam` key keeps working; other 1.4.0 keys are ignored.
* Each comment gets three independent judgments against its post: relevance, spam, and abuse. Abusive comments are held for review instead of being marked as spam.
* Comments are published only when confidently on-topic with low spam and abuse signals, and never past WordPress's own decision.
* Comments on the same post share one Jev request (up to 20), about 15x faster; a comment that breaks a request is isolated so the rest are still judged.
* Optional network-wide spam-verdict cache (shadow mode by default) and optional `jct_min_words` short-comment rule.
* Removed the link-count spam heuristic; the link count is passed to Jev as context.
* The Comments screen shows relevance, spam, abuse, and the decision; uninstall also removes the spam cache.
* Added translation tooling and a WP-CLI benchmark harness.

= 1.4.0 =
* Respect WordPress's own moderation — only downgrade to spam/hold, never publish past site policy.
* Skip blocklist-flagged comments (spam/trash) and pingbacks/trackbacks — no wasted API call.
* Add a `jct_include_author_details` filter and a privacy-policy disclosure.
* Add a drain concurrency lock, `uninstall.php` cleanup, translation loading, and a WP-Cron-disabled admin notice.

= 1.3.0 =
* Batched per-minute background drain replacing one cron event per comment, with self-healing retry.

= 1.2.0 =
* Asynchronous triage: the Jev call runs in the background, keeping comment submission fast.

= 1.1.0 =
* Added scam/phishing detection, structured state, a link heuristic, filterable thresholds, and a trusted-user short-circuit.

= 1.0.0 =
* Initial release: synchronous spam and toxicity triage.
