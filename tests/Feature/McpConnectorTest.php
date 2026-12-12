<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Fact;
use App\Models\McpToken;
use App\Models\Message;
use App\Models\Question;
use App\Models\User;
use App\Office\AgentModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

class McpConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private const VERIFIER = 'a-verifier-that-is-long-enough-for-pkce-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AgentModel::class, new FakeAgentModel);
    }

    private function challenge(string $verifier = self::VERIFIER): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function registerClient(): string
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::CALLBACK]])
            ->assertCreated()->json('client_id');
    }

    /** @return array<string, string> */
    private function authorizeQuery(string $clientId): array
    {
        return [
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'response_type' => 'code',
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
        ];
    }

    /** Sign in and press Allow: the code Claude gets back. */
    private function code(User $user, string $clientId): string
    {
        $redirect = $this->actingAs($user)->post('/oauth/authorize', [...$this->authorizeQuery($clientId), 'decision' => 'allow'])
            ->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('xyz', $query['state']);

        return $query['code'];
    }

    /** @return array{access_token: string, refresh_token: string} */
    private function connect(User $user): array
    {
        $clientId = $this->registerClient();
        $code = $this->code($user, $clientId);
        auth()->forgetGuards();

        $tokens = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code_verifier' => self::VERIFIER,
        ])->assertOk()->json();

        return $tokens + ['client_id' => $clientId];
    }

    /** @param array<string, mixed> $params */
    private function rpc(string $token, string $method, array $params = []): TestResponse
    {
        auth()->forgetGuards();

        return $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    /** @param array<string, mixed> $arguments */
    private function tool(string $token, string $name, array $arguments = []): array
    {
        $result = $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $arguments])->assertOk()->json('result');

        return ['error' => $result['isError'], 'data' => $result['isError'] ? $result['content'][0]['text'] : json_decode($result['content'][0]['text'], true)];
    }

    public function test_claude_finds_where_to_sign_in(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="'.url('.well-known/oauth-protected-resource').'", error="invalid_token"');

        $this->getJson('/.well-known/oauth-protected-resource')->assertOk()
            ->assertJson(['resource' => url('mcp'), 'authorization_servers' => [url('/')]]);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJson(['token_endpoint' => url('oauth/token'), 'registration_endpoint' => url('oauth/register'), 'code_challenge_methods_supported' => ['S256']]);
    }

    public function test_only_claude_can_register(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://evil.example/callback']])->assertStatus(400);
        $this->postJson('/oauth/register', ['redirect_uris' => ['http://localhost:33418/callback']])->assertCreated();
        $this->postJson('/oauth/register', ['redirect_uris' => [self::CALLBACK]])->assertCreated();
    }

    public function test_an_owner_connects_and_works_in_the_office(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Qassim']);
        $clientId = $this->registerClient();

        $this->actingAs($owner)->get('/oauth/authorize?'.http_build_query($this->authorizeQuery($clientId)))
            ->assertOk()->assertSee('Connect Claude?')->assertSee('claude.ai');

        $tokens = $this->connect($owner);

        $this->rpc($tokens['access_token'], 'initialize', ['protocolVersion' => '2025-06-18'])
            ->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18')->assertJsonPath('result.capabilities.tools.listChanged', false);
        $names = array_column($this->rpc($tokens['access_token'], 'tools/list')->json('result.tools'), 'name');
        $this->assertContains('send_message', $names);
        $this->assertNotContains('approve_website_change', $names);

        $overview = $this->tool($tokens['access_token'], 'office_overview');
        $this->assertFalse($overview['error']);
        $this->assertSame('Qassim', $overview['data']['you']['name']);

        $sent = $this->tool($tokens['access_token'], 'send_message', ['chat' => 'secretary', 'text' => 'Remind me to call the bank.']);
        $this->assertFalse($sent['error']);
        $this->assertSame($owner->id, Message::where('body', 'Remind me to call the bank.')->sole()->owner_id);
        $this->assertSame(1, AgentRun::where('channel', 'secretary')->count());

        $chat = $this->tool($tokens['access_token'], 'read_chat', ['chat' => 'secretary']);
        $this->assertSame('Remind me to call the bank.', $chat['data']['messages'][0]['text']);
        $this->assertSame('Qassim', $chat['data']['messages'][0]['from']);
    }

    public function test_a_notification_gets_no_answer(): void
    {
        $tokens = $this->connect(User::factory()->owner()->create());

        auth()->forgetGuards();
        $this->withToken($tokens['access_token'])->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
        $this->rpc($tokens['access_token'], 'resources/list')->assertJsonPath('error.code', -32601);
    }

    public function test_staff_cannot_connect(): void
    {
        $staff = User::factory()->create();
        $clientId = $this->registerClient();

        $redirect = $this->actingAs($staff)->post('/oauth/authorize', [...$this->authorizeQuery($clientId), 'decision' => 'allow'])
            ->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(self::CALLBACK.'?error=access_denied', $redirect);
        $this->assertStringNotContainsString('code=', $redirect);
    }

    public function test_a_code_needs_the_right_verifier_and_works_once(): void
    {
        $owner = User::factory()->owner()->create();
        $clientId = $this->registerClient();
        $code = $this->code($owner, $clientId);
        auth()->forgetGuards();
        $exchange = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK];

        $this->postJson('/oauth/token', [...$exchange, 'code_verifier' => str_repeat('b', 50)])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->postJson('/oauth/token', [...$exchange, 'code_verifier' => self::VERIFIER])->assertOk();
        $this->postJson('/oauth/token', [...$exchange, 'code_verifier' => self::VERIFIER])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    }

    public function test_a_refresh_gives_a_new_pair_and_ends_the_old_one(): void
    {
        $tokens = $this->connect(User::factory()->owner()->create());
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']];

        $new = $this->postJson('/oauth/token', $refresh)->assertOk()->json();

        $this->postJson('/oauth/token', $refresh)->assertStatus(400);
        $this->rpc($tokens['access_token'], 'ping')->assertUnauthorized();
        $this->rpc($new['access_token'], 'ping')->assertOk();
    }

    public function test_the_key_stops_when_the_person_is_no_longer_an_owner_or_is_disconnected(): void
    {
        $owner = User::factory()->owner()->create();
        $tokens = $this->connect($owner);

        $owner->forceFill(['disabled_at' => now()])->save();
        $this->rpc($tokens['access_token'], 'ping')->assertUnauthorized();

        $owner->forceFill(['disabled_at' => null])->save();
        $this->rpc($tokens['access_token'], 'ping')->assertOk();

        $this->actingAs($owner)->delete(route('mcp.connections.destroy', McpToken::sole()))->assertRedirect();
        $this->rpc($tokens['access_token'], 'ping')->assertUnauthorized();
    }

    public function test_another_owners_private_chat_stays_private(): void
    {
        $other = User::factory()->owner()->create();
        Message::create(['channel' => 'secretary', 'owner_id' => $other->id, 'user_id' => $other->id, 'body' => 'Private note.']);
        $tokens = $this->connect(User::factory()->owner()->create());

        $chat = $this->tool($tokens['access_token'], 'read_chat', ['chat' => 'secretary']);

        $this->assertSame([], $chat['data']['messages']);
    }

    public function test_only_the_boss_answers_questions(): void
    {
        $boss = User::factory()->owner()->create();
        $checker = User::factory()->owner()->create(['approves_website' => true]);
        $question = Question::create(['agent' => 'sec', 'question' => 'Which bank do we use?', 'why' => 'For the reminder.']);

        $refused = $this->tool($this->connect($checker)['access_token'], 'answer_question', ['id' => $question->id, 'answer' => 'NBB']);
        $this->assertTrue($refused['error']);
        $this->assertNull($question->fresh()->answered_at);

        $answered = $this->tool($this->connect($boss)['access_token'], 'answer_question', ['id' => $question->id, 'answer' => 'NBB']);
        $this->assertFalse($answered['error']);
        $this->assertSame('Which bank do we use: NBB', Fact::sole()->text);
    }
}
