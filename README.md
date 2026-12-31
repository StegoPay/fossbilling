# Crypto payments for FOSSBilling (StegoPay)

Your customers pay invoices in crypto on a hosted checkout. The money goes straight to your own wallets; your
signer holds the keys. Invoices are paid only from signed webhooks, after the payment is read back through the API.

> **Beta.** Tested end to end in a real FOSSBilling 0.8.9 install against StegoPay in test mode. Start in test mode
> and tell us what breaks.

Requires FOSSBilling 0.8 or later and PHP's `bcmath` and `curl` extensions.

## Install
1. Copy `library/Payment/Adapter/Cryptocurrency/` into the same folder of your FOSSBilling install.
2. **System > Payment Gateways**, **Install Locally** tab: install **Cryptocurrency**.
3. Open it and paste your test API key and test webhook signing secret. Turn on **Test mode**, **Enabled** and
   **Allow one time payments**, and save.
4. In the StegoPay dashboard, set the webhook URL to the gateway's **callback URL** (shown on the gateway page),
   for example `https://billing.example.com/ipn.php?gateway_id=3`. Test and live webhooks can share it.
5. Pay a test invoice, check it turns Paid, then add your live keys and turn test mode off.

Customers see the payment method as **Cryptocurrency** (you can rename it with the gateway's title). Under the pay
button there is a small, muted "Powered by StegoPay" line that links to stegopay.com; it is on by default, and *Powered
by: No* hides it. The checkout page they are sent to is StegoPay's hosted checkout.

## Settings
| Setting | |
|---|---|
| Live / test API key | `stego_live_…` / `stego_test_…` from the StegoPay dashboard. Stored as secrets (FOSSBilling never shows them again). |
| Live / test webhook signing secret | From the webhook you set up in step 4. |
| Test mode | FOSSBilling's own switch on the gateway page: which keys are used to start payments. |
| Accept late payments | Yes (default): pay the invoice when the full amount arrives after the 30-minute price quote ran out. No: such payments are only logged for you to check. |
| Powered by | Yes (default): the small "Powered by StegoPay" line under the pay button. No: hidden. |

## Currencies
Payments are priced in US dollars, converted with the rates in **System > Currencies**, so **USD must be set up
there** (FOSSBilling can update the rates for you). Without USD, a non-USD invoice shows the customer "not available"
and the reason goes to the system log. The invoice is credited in its own currency: a EUR 46.00 invoice is recorded as
EUR 46.00 even though the customer was asked for USD 50.00.

## What happens when
| Case | Result |
|---|---|
| Customer picks Cryptocurrency | A checkout is created (USD 0.50 minimum) and they are sent to it. Picking it again reuses the same checkout while it is open and the amount is unchanged. |
| Paid in full | Like FOSSBilling's own gateways: the amount goes onto the client's balance and the invoice is paid from it. The transaction's id is the StegoPay payment id. This happens once, however often the webhook repeats. |
| Paid after the price quote ran out | Paid (setting **Accept late payments**); off: logged for you to check |
| Paid twice (two checkouts), or the invoice was cancelled meanwhile | The money stays on the client's balance as credit |
| Underpaid / expired / still confirming | Logged on the transaction; the invoice stays unpaid |
| A webhook with a bad or old signature | Refused (HTTP 401) and kept as an Error transaction |

Every webhook shows up in **Invoices > Transactions** with a note saying what was done.

**Retries.** On PHP's own web server or mod_php, a webhook that could not be handled (for example the StegoPay API
could not be reached) is answered with an error and StegoPay sends it again. Under PHP-FPM, FOSSBilling answers
every webhook with 200 straight away and handles it afterwards, so a failure only shows as an **Error** transaction:
open it and press **Process** to run it again. The signature is checked against the time FOSSBilling received the
webhook, so re-running a stored one works while a replayed old one is still refused.

**Refunds:** crypto can't be sent back from here. Refund from your wallet, and adjust the invoice or the client's
balance in FOSSBilling.

Subscriptions (automatic recurring charges) aren't supported: crypto can't be pulled from a wallet. Recurring invoices
are paid one by one like any other invoice.

## Tests
```
php tests/run.php        # the shared core and the adapter against a stand-in FOSSBilling; no FOSSBilling needed
```
`tests/e2e/send_webhook.php` posts a signed webhook to a local install, the way StegoPay does.

## License
Apache-2.0 (see [LICENSE](LICENSE)), the same licence as FOSSBilling itself, so the adapter can live in a
FOSSBilling install or be offered upstream without a licence question.
