<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The streaming chat endpoint relays the AI service's NDJSON stream and keeps
 * the same persistence and audit guarantees as the non-streaming endpoint.
 */
class AssistantStreamTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
    }

    /** @param array<int, array<string, mixed>> $events */
    private function fakeAi(array $events): void
    {
        $body = implode('', array_map(fn ($e) => json_encode($e)."\n", $events));
        Http::fake(['*/chat/stream' => Http::response($body, 200, ['Content-Type' => 'application/x-ndjson'])]);
    }

    /** @return array<int, array<string, mixed>> */
    private function events(string $streamed): array
    {
        return array_map(
            fn ($l) => json_decode($l, true),
            array_values(array_filter(explode("\n", $streamed)))
        );
    }

    public function test_a_streamed_answer_is_relayed_saved_and_audited(): void
    {
        $this->fakeAi([
            ['type' => 'tool', 'name' => 'get_low_stock_products'],
            ['type' => 'token', 'text' => '**3 produits** '],
            ['type' => 'token', 'text' => 'sont sous le seuil.'],
            ['type' => 'done', 'result' => [
                'type' => 'message',
                'reply' => '**3 produits** sont sous le seuil.',
                'tool_calls' => [['name' => 'get_low_stock_products', 'args' => []]],
            ]],
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->post('/api/v1/agent/chat/stream', ['message' => 'Stock bas ?']);
        $response->assertOk();
        $events = $this->events($response->streamedContent());

        $this->assertSame(['start', 'tool', 'token', 'token', 'final'], array_column($events, 'type'));
        $final = end($events);
        $this->assertSame('message', $final['response_type']);
        $this->assertSame('**3 produits** sont sous le seuil.', $final['message']['content']);

        $this->assertSame(2, Message::where('conversation_id', $final['conversation_id'])->count());
        $this->assertTrue(AuditLog::where('actor', 'agent')->where('action', 'get_low_stock_products')->exists());

        // The user's JWT and the thread id are forwarded to the AI service.
        Http::assertSent(fn ($req) => $req['message'] === 'Stock bas ?'
            && $req['thread_id'] === "conv-{$final['conversation_id']}"
            && $req->hasHeader('Authorization'));
    }

    public function test_a_write_action_is_saved_as_a_pending_confirmation(): void
    {
        $this->fakeAi([
            ['type' => 'tool', 'name' => 'create_customer'],
            ['type' => 'done', 'result' => [
                'type' => 'confirmation_required',
                'action' => ['action' => 'create_customer', 'details' => ['name' => 'Atlas']],
            ]],
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->post('/api/v1/agent/chat/stream', ['message' => 'Crée le client Atlas']);
        $final = collect($this->events($response->streamedContent()))->firstWhere('type', 'final');

        $this->assertSame('confirmation_required', $final['response_type']);
        $this->assertSame('create_customer', $final['message']['pending_action']['action']);
        // Nothing was executed yet, so nothing is audited.
        $this->assertFalse(AuditLog::where('actor', 'agent')->exists());
    }

    public function test_an_unreachable_ai_service_becomes_an_error_event(): void
    {
        Http::fake(['*/chat/stream' => Http::response('down', 503)]);

        $response = $this->actingAs($this->user, 'api')
            ->post('/api/v1/agent/chat/stream', ['message' => 'Bonjour']);
        $events = $this->events($response->streamedContent());

        $this->assertSame('error', end($events)['type']);
    }

    public function test_another_users_conversation_cannot_be_continued(): void
    {
        $other = User::create(['email' => 'o@t.t', 'password' => 'x', 'role' => 'employee']);
        $conversation = \App\Models\Conversation::create(['user_id' => $other->id, 'title' => 'x']);

        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/agent/chat/stream', ['message' => 'Hi', 'conversation_id' => $conversation->id])
            ->assertNotFound();
    }

    public function test_an_empty_message_is_rejected(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson('/api/v1/agent/chat/stream', ['message' => '  '])
            ->assertStatus(400);
    }
}
