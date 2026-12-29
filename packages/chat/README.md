# CoreX Chat (`corex/chat`)

Tenant-safe integration layer uniting CoreX context/tenancy with the complete vendored Chatom suite:

- `chatom/core`
- `chatom/attachments`
- `chatom/forum`
- `chatom/poll`
- `chatom/voice-message`
- `chatom/webhooks`

## Usage

```php
use CoreX\Chat\Contracts\ChatCapabilities;
use CoreX\Chat\Contracts\ChatGateway;

$caps = $app->make(ChatCapabilities::class)->report();
$gateway = $app->make(ChatGateway::class);
$channel = $gateway->openChannel(space: $spaceId, name: 'support-1', title: 'Support', createdBy: $actor);
$gateway->sendText(space: $spaceId, channel: $channel->id, sender: $actor, body: 'Hello');
```
