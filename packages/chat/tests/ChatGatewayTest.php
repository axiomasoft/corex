<?php

declare(strict_types=1);

namespace CoreX\Chat\Tests;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use CoreX\Chat\Internal\ChatomGateway;
use CoreX\Chat\Internal\CoreXTenantContextBridge;
use CoreX\Chat\Internal\InstalledChatCapabilities;
use CoreX\Context\Contracts\TenancyManager;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use DateTimeImmutable;
use DomainException;
use Mockery;

function makeChannelView(SpaceId $spaceId, ChannelId $channelId): ChannelView
{
    $now = new DateTimeImmutable('2026-12-29T12:00:00Z');

    return new ChannelView(
        id: $channelId,
        space: $spaceId,
        type: 'support',
        name: 'thr-1',
        title: 'Support',
        frozen: false,
        revision: 1,
        memberCount: 1,
        settings: null,
        extraData: null,
        lastMessageAt: null,
        archivedAt: null,
        lockedAt: null,
        createdAt: $now,
        updatedAt: $now,
    );
}

it('projects active CoreX tenant identity without I/O', function (): void {
    $tenancy = Mockery::mock(TenancyManager::class);
    $tenancy->shouldReceive('context')
        ->once()
        ->andReturn(new TenantContext(new AccountRef('acc-123', 'acc-123', 'active', [], [])));

    $bridge = new CoreXTenantContextBridge($tenancy);
    expect($bridge->current()?->value)->toBe('acc-123');
});

it('returns null tenant key when CoreX tenancy is inactive', function (): void {
    $tenancy = Mockery::mock(TenancyManager::class);
    $tenancy->shouldReceive('context')->once()->andReturnNull();

    $bridge = new CoreXTenantContextBridge($tenancy);
    expect($bridge->current())->toBeNull();
});

it('reports installed Chatom capabilities honoring config flags', function (): void {
    $caps = (new InstalledChatCapabilities(['voice_message' => false]))->report();

    expect($caps->core)->toBeTrue()
        ->and($caps->attachments)->toBeTrue()
        ->and($caps->forum)->toBeTrue()
        ->and($caps->poll)->toBeTrue()
        ->and($caps->voiceMessage)->toBeFalse()
        ->and($caps->webhooks)->toBeTrue()
        ->and($caps->enabledModules())->not->toContain('voice-message')
        ->and($caps->enabledModules())->toContain('forum', 'poll', 'attachments', 'webhooks');
});

it('rejects cross-space channel lookups in ChatomGateway', function (): void {
    $spaceA = SpaceId::from('space-a');
    $spaceB = SpaceId::from('space-b');
    $channelId = ChannelId::from('chan-1');

    $spaces = Mockery::mock(Spaces::class);
    $channels = Mockery::mock(Channels::class);
    $messages = Mockery::mock(Messages::class);

    $channels->shouldReceive('find')
        ->once()
        ->withArgs(fn (FindChannel $q): bool => $q->channel->equals($channelId) && $q->space?->equals($spaceA) === true)
        ->andReturn(makeChannelView($spaceB, $channelId));

    $gateway = new ChatomGateway($spaces, $channels, $messages);

    expect(fn () => $gateway->channel($spaceA, $channelId))
        ->toThrow(DomainException::class, 'chat_channel_space_mismatch');
});

it('validates space boundary on openChannel and delegates sendText', function (): void {
    $spaceId = SpaceId::from('space-a');
    $channelId = ChannelId::from('chan-1');
    $actor = ActorRef::of('user', 'u-1');
    $now = new DateTimeImmutable('2026-12-29T12:00:00Z');

    $spaceView = new SpaceView($spaceId, ['attachments'], ['support']);
    $channelView = makeChannelView($spaceId, $channelId);

    $spaces = Mockery::mock(Spaces::class);
    $spaces->shouldReceive('find')->once()->withArgs(fn (FindSpace $q): bool => $q->space->equals($spaceId))->andReturn($spaceView);

    $channels = Mockery::mock(Channels::class);
    $channels->shouldReceive('create')->once()->withArgs(fn (CreateChannel $c): bool => $c->name === 'thr-1' && $c->title === 'Support')->andReturn($channelView);
    $channels->shouldReceive('find')->twice()->andReturn($channelView);
    $channels->shouldReceive('query')->once()->withArgs(fn (QueryChannels $q): bool => $q->limit === 20)->andReturn(new Page([], null));

    $doc = MessageDocument::fromPlainText('Hello');
    $messageView = new MessageView(
        id: MessageId::from('msg-1'),
        channel: $channelId,
        sender: $actor,
        type: MessageType::Regular,
        status: MessageStatus::Sent,
        content: $doc,
        body: 'Hello',
        silent: false,
        replyTo: null,
        parent: null,
        reactions: [],
        clientMessageId: 'cmd-1',
        position: 1,
        revision: 1,
        extraData: null,
        nodes: [],
        contributions: [],
        extra: [],
        editedAt: null,
        createdAt: $now,
        updatedAt: $now,
    );
    $sendResult = new SendMessageResult($messageView, ReceiptCode::Created);

    $messages = Mockery::mock(Messages::class);
    $messages->shouldReceive('send')->once()->withArgs(fn (SendMessage $m): bool => $m->clientMessageId === 'cmd-1')->andReturn($sendResult);
    $messages->shouldReceive('history')->once()->withArgs(fn (MessageHistory $h): bool => $h->limit === 10)->andReturn(new Page([], null));

    $gateway = new ChatomGateway($spaces, $channels, $messages);

    expect($gateway->openChannel(space: $spaceId, name: 'thr-1', title: 'Support', createdBy: $actor))->toBe($channelView)
        ->and($gateway->sendText(space: $spaceId, channel: $channelId, sender: $actor, body: 'Hello', clientMessageId: 'cmd-1'))->toBe($sendResult)
        ->and($gateway->listChannels(space: $spaceId, viewer: $actor, limit: 20)->items)->toBe([])
        ->and($gateway->history(space: $spaceId, channel: $channelId, limit: 10)->items)->toBe([]);
});
