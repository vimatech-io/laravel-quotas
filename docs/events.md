# Events

The events the package dispatches and when.

| Event | Dispatched when |
|---|---|
| `UsageLimitReached` | a counter reaches its limit |
| `UsageReset` | a counter rolls over into a new period |
| `SubscriptionCreated` | a local subscription is created |
| `SubscriptionCancelled` | a local subscription is cancelled |
| `PlanChanged` | a local subscription's plan is swapped |

The last three fire for the `local` resolver only. Under Cashier, listen to Cashier's own webhook events.

`UsageReset` fires for every counter that rolls over, including the counter of a feature the billable's current plan no longer grants (counters are kept across plan changes). A listener that announces an allowance is back should check `$billable->hasFeature($event->feature)` first.
