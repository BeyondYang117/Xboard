# Changelog

## 2026-11-27

- Added the BEpusdt payment plugin with configurable gateway URL, API token, fiat currency, and USDT network selection.
- Added signed order creation and signature-verified success callback handling.
- Added focused payment plugin tests for request signing, amount conversion, callback status, and callback signature validation.
- Fixed BEpusdt network and fiat select options to match the admin payment form's expected `{value, label}` list format.
- Fixed BEpusdt order amount serialization/signing for numeric JSON amounts and surfaced sanitized gateway rejection messages for diagnostics.

## 2026-11-30

- Improved Telegram group command guidance: explain that the action must be performed in a private chat and provide a deep-link button to open the bot privately when its username can be resolved.
- Updated Telegram feature coverage to verify the private-chat deep link and ensure group responses do not disclose account data.

- Group-command private-chat buttons now preserve allowlisted destinations such as `/coupon`; clicking the Telegram Start button opens the matching private command flow without forwarding arguments or auto-claiming a coupon.
