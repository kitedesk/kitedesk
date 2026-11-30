<?php

use App\Domain\Accounts\Enums\TicketAccess;
use App\Domain\Tickets\Actions\AddMessage;
use App\Domain\Tickets\Events\TicketUpdated;
use App\Domain\Tickets\Models\Ticket;
use App\Domain\Tickets\Notifications\TicketMentioned;
use App\Domain\Tickets\Notifications\TicketReplied;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->agent = User::factory()->agent()->create();
    $this->colleague = User::factory()->lightAgent()->create(['name' => 'Jane Doe']);
    $this->requester = User::factory()->create();
    $this->ticket = Ticket::factory()->for($this->requester, 'requester')->create();
    $this->other = Ticket::factory()->create();
});

function mention(User $user): string
{
    return '<span data-type="mention" data-id="'.$user->id.'" data-label="'.$user->name.'">@'.$user->name.'</span>';
}

function ticketReference(Ticket $ticket): string
{
    return '<a data-type="ticket" data-id="'.$ticket->id.'" href="/agent/tickets/'.$ticket->id.'">'.$ticket->reference().'</a>';
}

test('agents mentioned in an internal note are notified once', function () {
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('agent.tickets.messages.store', $this->ticket), [
            'body' => '<p>'.mention($this->colleague).' and again '.mention($this->colleague).', see '.ticketReference($this->other).'</p>',
            'is_internal' => true,
        ])
        ->assertSessionHasNoErrors();

    $body = $this->ticket->messages()->sole()->body;
    expect($body)->toContain('data-type="mention" data-id="'.$this->colleague->id.'"')
        ->toContain('data-type="ticket" data-id="'.$this->other->id.'"');

    Notification::assertSentToTimes($this->colleague, TicketMentioned::class, 1);
    Notification::assertSentTo($this->colleague, TicketMentioned::class, function (TicketMentioned $notification, array $channels) {
        $data = $notification->toArray($this->colleague);

        return $channels === ['mail', 'database']
            && $data['kind'] === 'ticket_mentioned'
            && $data['author'] === $this->agent->name
            && str_contains($data['excerpt'], '@Jane Doe');
    });
});

test('authors, customers and unknown ids are never notified', function () {
    Notification::fake();

    app(AddMessage::class)->handle(
        $this->ticket,
        $this->agent,
        '<p>'.mention($this->agent).mention($this->requester).'<span data-type="mention" data-id="999999">@Ghost</span></p>',
        isInternal: true,
    );

    Notification::assertNotSentTo([$this->agent, $this->requester], TicketMentioned::class);
    Notification::assertCount(0);
});

test('public replies and customer messages keep mentions and ticket links as plain text', function () {
    Notification::fake();

    app(AddMessage::class)->handle($this->ticket, $this->agent, '<p>'.mention($this->colleague).' '.ticketReference($this->other).'</p>');
    app(AddMessage::class)->handle($this->ticket, $this->requester, '<p>'.mention($this->colleague).'</p>', isInternal: true);

    [$reply, $customerMessage] = $this->ticket->messages()->oldest('id')->pluck('body')->all();

    expect($reply)->toBe('<p>@Jane Doe '.e($this->other->reference()).'</p>')
        ->and($customerMessage)->toBe('<p>@Jane Doe</p>');
    // Only the agent's reply tags the colleague; the customer's markup is ignored.
    Notification::assertSentToTimes($this->colleague, TicketMentioned::class, 1);
});

test('teammates tagged in a public reply are notified, without their id reaching the customer', function () {
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('agent.tickets.messages.store', $this->ticket), ['body' => '<p>'.mention($this->colleague).' will follow up.</p>'])
        ->assertSessionHasNoErrors();

    $reply = $this->ticket->messages()->sole();
    expect($reply->body)->toBe('<p>@Jane Doe will follow up.</p>');

    Notification::assertSentToTimes($this->colleague, TicketMentioned::class, 1);
    Notification::assertSentTo($this->requester, TicketReplied::class);
    Notification::assertNotSentTo($this->colleague, TicketReplied::class);
});

test('customers tagged in a public reply are copied on the ticket and get the reply', function () {
    Notification::fake();
    $updates = [];
    Event::listen(TicketUpdated::class, function (TicketUpdated $event) use (&$updates) {
        if (isset($event->changes['collaborators'])) {
            $updates[] = $event->changes['collaborators'];
        }
    });

    $existingCc = User::factory()->create();
    $this->ticket->collaborators()->attach($existingCc);
    $newPerson = User::factory()->create(['email' => 'new@example.com']);

    app(AddMessage::class)->handle(
        $this->ticket,
        $this->agent,
        '<p>'.mention($newPerson).' '.mention($existingCc).' '.mention($this->requester).'</p>',
    );

    expect($this->ticket->collaboratorIds())->toEqualCanonicalizing([$existingCc->id, $newPerson->id])
        ->and($updates)->toHaveCount(1)
        ->and($updates[0]['to'])->toContain('new@example.com');

    Notification::assertSentTo([$this->requester, $existingCc, $newPerson], TicketReplied::class);
    Notification::assertNotSentTo([$this->requester, $existingCc, $newPerson], TicketMentioned::class);
});

test('a customer\'s own reply never copies the people it tags', function () {
    Notification::fake();
    $stranger = User::factory()->create();

    app(AddMessage::class)->handle($this->ticket, $this->requester, '<p>'.mention($stranger).' '.mention($this->colleague).'</p>');

    expect($this->ticket->collaboratorIds())->toBe([]);
    Notification::assertNotSentTo($this->colleague, TicketMentioned::class);
});

test('the public reply picker lists the people on the ticket first, then teammates, then other customers', function () {
    $this->requester->update(['name' => 'Zoe Requester']);
    $cc = User::factory()->create(['name' => 'Yan Copied']);
    $this->ticket->collaborators()->attach($cc);
    $customer = User::factory()->create(['name' => 'Abe Customer']);

    $this->actingAs($this->agent)
        ->getJson(route('agent.search', ['q' => '', 'ticket_id' => $this->ticket->id]))
        ->assertOk()
        ->assertJsonPath('users.0.id', $cc->id)
        ->assertJsonPath('users.0.role', 'cc')
        ->assertJsonPath('users.1.id', $this->requester->id)
        ->assertJsonPath('users.1.role', 'requester')
        ->assertJsonPath('users.2.role', 'agent')
        ->assertJsonPath('users.4.id', $customer->id)
        ->assertJsonPath('users.4.role', 'customer');

    $restricted = User::factory()->withPermissions([], TicketAccess::Assigned)->create();
    $this->actingAs($restricted)
        ->getJson(route('agent.search', ['q' => '', 'ticket_id' => $this->ticket->id]))
        ->assertForbidden();
});

test('the mention picker searches staff only, from the first letter', function () {
    User::factory()->create(['name' => 'Jack Customer']);
    $this->agent->update(['name' => 'Agent Smith', 'email' => 'smith@example.com']);
    $this->colleague->update(['email' => 'jane@example.com']);

    $this->actingAs($this->agent)
        ->getJson(route('agent.search', ['q' => 'J', 'staff_only' => 1]))
        ->assertOk()
        ->assertJsonPath('tickets', [])
        ->assertJsonCount(1, 'users')
        ->assertJsonPath('users.0.id', $this->colleague->id);

    $this->actingAs($this->requester)
        ->getJson(route('agent.search', ['q' => 'J', 'staff_only' => 1]))
        ->assertForbidden();
});
