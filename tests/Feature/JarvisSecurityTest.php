<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\CategorizationRule;
use App\Models\Goal;
use App\Models\InvestmentOperation;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DefaultCategories;
use App\Support\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDef;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class JarvisSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var array<string, int> paramètre de route => id d'une ressource de l'utilisateur */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['password' => 'secret123', 'profile' => ['target_allocation' => ['etf' => 60, 'cash' => 40]]]);
        DefaultCategories::seed($this->user);
        $cat = $this->user->categories()->where('name', 'Courses')->first();
        $checking = Account::create(['user_id' => $this->user->id, 'name' => 'Compte secret Ivan', 'type' => 'checking', 'institution' => 'Banque Confidentielle', 'opening_balance' => 1000]);
        $pea = Account::create(['user_id' => $this->user->id, 'name' => 'PEA perso', 'type' => 'pea', 'opening_balance' => 0, 'opened_at' => '2020-01-01']);
        $livret = Account::create(['user_id' => $this->user->id, 'name' => 'Livret', 'type' => 'livret_a', 'opening_balance' => 20000]);
        $asset = Asset::create(['user_id' => $this->user->id, 'symbol' => 'CW8', 'name' => 'World', 'asset_class' => 'etf', 'current_price' => 500, 'pea_eligible' => true]);
        $tx = Transaction::create(['user_id' => $this->user->id, 'account_id' => $checking->id, 'category_id' => $cat->id, 'type' => 'expense', 'amount' => 42, 'date' => now()->subMonth()->format('Y-m-d'), 'description' => 'LIBELLE-SECRET-XYZ', 'notes' => 'NOTE-PRIVEE-ABC']);
        Transaction::create(['user_id' => $this->user->id, 'account_id' => $checking->id, 'type' => 'income', 'amount' => 3000, 'date' => now()->subMonth()->format('Y-m-d'), 'description' => 'VIR SALAIRE CONFIDENTIEL']);
        Transaction::create(['user_id' => $this->user->id, 'account_id' => $checking->id, 'transfer_account_id' => $pea->id, 'type' => 'transfer', 'amount' => 1000, 'date' => now()->subMonths(2)->format('Y-m-d')]);
        $op = InvestmentOperation::create(['user_id' => $this->user->id, 'account_id' => $pea->id, 'asset_id' => $asset->id, 'type' => 'buy', 'quantity' => 1, 'price' => 480, 'date' => now()->subMonths(2)->format('Y-m-d'), 'notes' => 'NOTE-ORDRE-SECRETE']);
        $this->ids = [
            'account' => $checking->id, 'category' => $cat->id, 'transaction' => $tx->id, 'asset' => $asset->id, 'operation' => $op->id,
            'budget' => Budget::create(['user_id' => $this->user->id, 'category_id' => $cat->id, 'amount' => 300])->id,
            'goal' => Goal::create(['user_id' => $this->user->id, 'name' => 'Apport', 'target_amount' => 10000, 'account_id' => $livret->id])->id,
            'recurring' => RecurringTransaction::create(['user_id' => $this->user->id, 'account_id' => $checking->id, 'type' => 'expense', 'amount' => 10, 'description' => 'ABONNEMENT-SECRET', 'next_date' => now()->addDays(3)->format('Y-m-d')])->id,
            'rule' => CategorizationRule::where('user_id', $this->user->id)->value('id'),
            'alert' => Alert::create(['user_id' => $this->user->id, 'type' => 'custom', 'message' => 'ALERTE-PRIVEE'])->id,
        ];
    }

    private function request(string $method, string $uri, string $token, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->json($method, $uri, $data);
    }

    /** @return array<int, array{0: string, 1: string}> [méthode, uri] des routes protégées hors snapshot */
    private function protectedRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            /** @var RouteDef $route */
            if (! str_starts_with($route->uri(), 'api/') || ! in_array('auth:sanctum', $route->gatherMiddleware(), true)
                || $route->uri() === 'api/jarvis/snapshot') {
                continue;
            }
            $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) ($this->ids[$m[1]] ?? 1), $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = [$method, $uri];
            }
        }

        return $out;
    }

    public function test_login_and_register_issue_app_tokens_that_expire_in_30_days(): void
    {
        $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'secret123'])->assertOk();
        $this->postJson('/api/register', ['name' => 'B', 'email' => 'b@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123'])->assertCreated();

        foreach (PersonalAccessToken::all() as $t) {
            $this->assertSame(['app'], $t->abilities);
            $this->assertEqualsWithDelta(30, now()->diffInDays($t->expires_at), 0.01);
        }
    }

    public function test_jarvis_token_is_forbidden_on_every_other_route(): void
    {
        $token = ApiTokens::issueJarvisToken($this->user)->plainTextToken;
        $routes = $this->protectedRoutes();
        $tables = ['users', 'accounts', 'categories', 'transactions', 'budgets', 'goals', 'recurring_transactions',
            'assets', 'investment_operations', 'categorization_rules', 'alerts', 'personal_access_tokens'];
        $before = array_map(fn ($t) => DB::table($t)->count(), array_combine($tables, $tables));
        $this->assertGreaterThan(50, count($routes), 'Inventaire des routes incomplet');

        foreach ($routes as [$method, $uri]) {
            $this->request($method, $uri, $token, ['password' => 'secret123'])
                ->assertStatus(403, "$method $uri devrait refuser un jeton jarvis:read");
        }

        // Rien n'a été modifié ni supprimé
        $this->assertDatabaseHas('users', ['id' => $this->user->id]);
        $this->assertSame(1, Transaction::where('id', $this->ids['transaction'])->where('amount', 42)->count());
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), array_combine($tables, $tables)));
    }

    public function test_jarvis_token_cannot_delete_the_account(): void
    {
        $token = ApiTokens::issueJarvisToken($this->user)->plainTextToken;
        $this->request('DELETE', '/api/me', $token, ['password' => 'secret123'])->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $this->user->id]);
        // 403 avant toute résolution de modèle : pas de 404 qui révélerait l'existence d'un id
        $this->request('DELETE', '/api/accounts/999999', $token)->assertForbidden();
    }

    public function test_app_token_cannot_read_the_jarvis_snapshot(): void
    {
        $token = ApiTokens::issueAppToken($this->user)->plainTextToken;
        $this->request('GET', '/api/jarvis/snapshot', $token)->assertForbidden();
        $this->request('GET', '/api/dashboard', $token)->assertOk();
    }

    public function test_legacy_wildcard_tokens_keep_working(): void
    {
        $legacy = $this->user->createToken('api-token')->plainTextToken; // capacités ["*"], comme avant
        $this->request('GET', '/api/me', $legacy)->assertOk();
        $this->request('GET', '/api/dashboard', $legacy)->assertOk();
    }

    public function test_expired_tokens_are_rejected_with_401(): void
    {
        $app = ApiTokens::issueAppToken($this->user);
        $jarvis = ApiTokens::issueJarvisToken($this->user);
        $this->request('GET', '/api/me', $app->plainTextToken)->assertOk();

        $this->travel(31)->days();
        $this->request('GET', '/api/me', $app->plainTextToken)->assertUnauthorized();
        $this->request('GET', '/api/jarvis/snapshot', $jarvis->plainTextToken)->assertOk();

        $this->travel(60)->days();
        $this->request('GET', '/api/jarvis/snapshot', $jarvis->plainTextToken)->assertUnauthorized();
    }

    public function test_token_lifetime_is_configurable(): void
    {
        config(['sanctum.app_token_ttl_days' => 7]);
        $token = ApiTokens::issueAppToken($this->user);
        $this->assertEqualsWithDelta(7, now()->diffInDays($token->accessToken->expires_at), 0.01);
    }

    public function test_snapshot_contains_aggregates_and_no_labels_or_notes(): void
    {
        $token = ApiTokens::issueJarvisToken($this->user)->plainTextToken;
        $res = $this->request('GET', '/api/jarvis/snapshot', $token)->assertOk()
            ->assertJsonStructure([
                'generated_at', 'currency',
                'net_worth' => ['total', 'assets', 'liabilities', 'by_group', 'by_account_type'],
                'allocation' => ['total', 'by_class'],
                'savings_rate_3m' => ['income', 'expense', 'savings', 'rate_pct', 'months'],
                'target_allocation_gap' => ['total', 'by_class' => ['etf' => ['target_pct', 'actual_pct', 'gap_pct', 'gap_value']]],
                'goals' => [['name', 'target_amount', 'current', 'percent', 'remaining']],
                'regulatory_ceilings' => [['type', 'ceiling', 'used', 'remaining', 'used_pct']],
            ]);

        $body = $res->getContent();
        foreach (['LIBELLE-SECRET-XYZ', 'NOTE-PRIVEE-ABC', 'VIR SALAIRE', 'NOTE-ORDRE-SECRETE', 'ABONNEMENT-SECRET', 'ALERTE-PRIVEE',
            'Compte secret Ivan', 'Banque Confidentielle', 'PEA perso', 'Courses'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "Le snapshot expose « $secret »");
        }
        $keys = [];
        $json = $res->json();
        array_walk_recursive($json, function ($v, $k) use (&$keys) {
            $keys[] = $k;
        });
        $this->assertEmpty(array_intersect($keys, ['description', 'notes', 'institution', 'account_name']));

        $this->assertEquals(3000, $res->json('savings_rate_3m.income'));
        $this->assertEquals(98.6, $res->json('savings_rate_3m.rate_pct'));
        $pea = collect($res->json('regulatory_ceilings'))->firstWhere('type', 'pea');
        $this->assertEquals(1000, $pea['used']);
        $this->assertEquals(149000, $pea['remaining']);
        $livret = collect($res->json('regulatory_ceilings'))->firstWhere('type', 'livret_a');
        $this->assertEquals(2950, $livret['remaining']);
    }

    public function test_jarvis_token_command(): void
    {
        $this->assertSame(0, Artisan::call('jarvis:token', ['email' => $this->user->email]));
        $output = Artisan::output();
        $token = PersonalAccessToken::where('name', 'jarvis')->sole();
        $this->assertSame(['jarvis:read'], $token->abilities);
        $this->assertEqualsWithDelta(90, now()->diffInDays($token->expires_at), 0.01);
        $this->assertMatchesRegularExpression('/^'.$token->id.'\|\w{40,}$/m', $output);

        $this->assertSame(1, Artisan::call('jarvis:token', ['email' => 'inconnu@example.com']));
        $this->assertSame(1, PersonalAccessToken::where('name', 'jarvis')->count());
    }
}
