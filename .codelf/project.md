# Project Notes

Xboard is a Laravel 12 application with a Vue-based user portal and a plugin system. Core plugins live in `plugins-core/<PluginCode>` and expose a `Plugin.php` class plus a `config.json` manifest.

Payment plugins implement `App\Contracts\PaymentInterface` and register their method in the `available_payment_methods` hook. Admin-configurable fields come from `form()`, `pay()` returns the gateway redirect response, and `notify()` verifies the gateway callback and maps it to Xboard's `trade_no` and `callback_no` fields.

BEpusdt integration is in `plugins-core/Bepusdt`. It uses BEpusdt's signed JSON create-transaction API and supports selecting an API URL, API token, fiat currency, and supported USDT trade type. Keep gateway credentials in the payment record's protected config; never add real credentials to source control.

Payment plugin `select_options` must be a list of `{value, label}` records. The admin payment form renders those options as an array; associative maps are not compatible. BEpusdt order amounts are sent as JSON numbers and signed using their numeric representation to match BEpusdt's API semantics.

Core plugins are loaded by `App\Services\Plugin\PluginManager`; they are not necessarily discoverable through Composer's normal plugin namespace mapping. Unit tests for a core plugin should explicitly require its `Plugin.php` file when testing it directly.

Telegram bot command handling lives in `plugins-core/Telegram/Plugin.php`. User/account commands are private-chat-only; group invocations should return a short privacy-safe explanation and, when the bot username is available, a deep-link button to `https://t.me/<bot>?start=group_<allowlisted-command>`. The private `/start` handler validates that payload against the configured safe command list and dispatches it without carrying arbitrary group arguments or executing coupon claims automatically. Resolve and cache the bot username using the Telegram `getMe` API rather than hard-coding it.
