<?php

use App\Models\Device;
use App\Models\GoogleCalendar;
use App\Models\GoogleToken;
use App\Models\User;
use App\Services\Devices\DevicePairingService;
use App\Services\Google\ApiclientCalendarEventsReader;
use App\Services\Google\CalendarListReader;
use App\Services\Google\GoogleAccounts;
use App\Services\Google\GoogleApiException;
use App\Services\Google\GoogleClientFactory;
use App\Services\Google\GoogleOAuthClient;
use Google\Service\Calendar\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeCalendarListReader;
use Tests\Support\FakeGoogleOAuthClient;

/**
 * Several Google accounts, added from the phone: OAuth in the phone's
 * browser, calendars picked per account, extra accounts bring calendars only.
 */
function idToken(string $email): string
{
    $part = fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

    return $part(['alg' => 'none']).'.'.$part(['email' => $email]).'.sig';
}

beforeEach(function () {
    config(['mobile.public_url' => 'https://pc.tailnet.ts.net:8446']);
    $this->owner = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $code = app(DevicePairingService::class)->start($this->owner, 'Pixel', [Device::SCOPE_CHAT]);
    $this->auth = ['Authorization' => 'Bearer '.$this->postJson('/mobile/pair', ['code' => $code->code])->json('token')];

    $this->oauth = new FakeGoogleOAuthClient;
    $this->app->instance(GoogleOAuthClient::class, $this->oauth);
    $this->calendars = new FakeCalendarListReader;
    $this->app->instance(CalendarListReader::class, $this->calendars);
});

/** Run the phone's consent flow for $email; returns the callback response. */
function addAccountFromPhone(string $email): TestResponse
{
    test()->oauth->exchangeHandler = fn (string $code): array => [
        'access_token' => 'at-'.$email,
        'refresh_token' => 'rt-'.$email,
        'expires_in' => 3600,
        'scope' => 'https://www.googleapis.com/auth/calendar.readonly openid email',
        'id_token' => idToken($email),
    ];

    $url = test()->postJson('/mobile/google/link', [], test()->auth)->assertOk()->json('url');
    $start = test()->get(parse_url($url, PHP_URL_PATH))->assertRedirect();
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

    return test()->get('/mobile/google/callback?code=abc&state='.$query['state']);
}

it('adds the first account from the phone as the primary one, with its main calendar selected', function () {
    $this->calendars->lists['me@gmail.com'] = [
        ['id' => 'me@gmail.com', 'summary' => 'Yo', 'primary' => true, 'color' => '#33b679'],
        ['id' => 'es.spain#holiday@group.v.calendar.google.com', 'summary' => 'Festivos', 'primary' => false, 'color' => null],
    ];

    addAccountFromPhone('me@gmail.com')->assertOk()->assertSee('Cuenta añadida')->assertSee('me@gmail.com');

    $account = GoogleToken::query()->sole();
    expect($account->email)->toBe('me@gmail.com')
        ->and($account->is_primary)->toBeTrue()
        ->and($account->refresh_token)->toBe('rt-me@gmail.com')
        ->and(GoogleCalendar::query()->where('selected', true)->pluck('summary')->all())->toBe(['Yo'])
        ->and($this->oauth->authorizationRedirects)->toBe(['https://pc.tailnet.ts.net:8446/mobile/google/callback'])
        ->and($this->oauth->exchangeRedirects)->toBe(['https://pc.tailnet.ts.net:8446/mobile/google/callback']);
});

it('adds a second account as calendars-only and lists both', function () {
    addAccountFromPhone('me@gmail.com');
    addAccountFromPhone('work@company.com');

    $response = $this->getJson('/mobile/google/accounts', $this->auth)->assertOk();

    expect($response->json('redirect_uri'))->toBe('https://pc.tailnet.ts.net:8446/mobile/google/callback')
        ->and($response->json('accounts.*.email'))->toBe(['me@gmail.com', 'work@company.com'])
        ->and($response->json('accounts.*.primary'))->toBe([true, false])
        ->and($response->json('accounts.1.calendars.0'))->toMatchArray(['summary' => 'work@company.com', 'selected' => true]);
});

it('updates the same account on a repeat consent instead of adding it twice', function () {
    addAccountFromPhone('me@gmail.com');
    $this->oauth->exchangeHandler = fn (): array => ['access_token' => 'at-new', 'expires_in' => 3600, 'id_token' => idToken('ME@gmail.com')];

    $url = $this->postJson('/mobile/google/link', [], $this->auth)->json('url');
    $start = $this->get(parse_url($url, PHP_URL_PATH));
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->get('/mobile/google/callback?code=x&state='.$query['state'])->assertOk();

    $account = GoogleToken::query()->sole();
    expect($account->access_token)->toBe('at-new')
        ->and($account->refresh_token)->toBe('rt-me@gmail.com');
});

it('claims a primary account from before emails were stored', function () {
    $legacy = GoogleToken::create(['user_id' => $this->owner->id, 'access_token' => 'old', 'refresh_token' => 'rt-old', 'expires_at' => now(), 'scopes' => [], 'is_primary' => true]);

    app(GoogleAccounts::class)->link($this->owner, ['access_token' => 'fresh', 'expires_in' => 3600, 'id_token' => idToken('me@gmail.com')]);

    expect(GoogleToken::query()->sole()->id)->toBe($legacy->id)
        ->and($legacy->fresh()?->email)->toBe('me@gmail.com')
        ->and($legacy->fresh()?->refresh_token)->toBe('rt-old');
});

it('uses each link and each state once', function () {
    $url = $this->postJson('/mobile/google/link', [], $this->auth)->json('url');
    $path = parse_url($url, PHP_URL_PATH);

    $start = $this->get($path)->assertRedirect();
    $this->get($path)->assertStatus(410);

    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->get('/mobile/google/callback?code=a&state='.$query['state'])->assertOk();
    $this->get('/mobile/google/callback?code=a&state='.$query['state'])->assertStatus(400);
    $this->get('/mobile/google/callback?code=a&state=forged')->assertStatus(400);
});

it('stores nothing when the owner cancels in Google', function () {
    $url = $this->postJson('/mobile/google/link', [], $this->auth)->json('url');
    $start = $this->get(parse_url($url, PHP_URL_PATH));
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

    $this->get('/mobile/google/callback?error=access_denied&state='.$query['state'])->assertStatus(400)->assertSee('cancelado');

    expect(GoogleToken::query()->count())->toBe(0);
});

it('keeps the account when the calendar list fails, and syncs later', function () {
    $this->calendars->failing = true;
    addAccountFromPhone('me@gmail.com')->assertOk();
    expect(GoogleCalendar::query()->count())->toBe(0);

    $this->calendars->failing = false;
    $account = GoogleToken::query()->sole();
    $this->postJson("/mobile/google/accounts/{$account->id}/sync", [], $this->auth)
        ->assertOk()
        ->assertJsonPath('account.calendars.0.selected', true);
});

it('selects calendars and refuses to disconnect the primary account', function () {
    addAccountFromPhone('me@gmail.com');
    addAccountFromPhone('work@company.com');
    $work = GoogleToken::query()->where('email', 'work@company.com')->sole();
    $calendar = $work->calendars()->sole();

    $this->patchJson("/mobile/google/calendars/{$calendar->id}", ['selected' => false], $this->auth)
        ->assertOk()
        ->assertJsonPath('calendar.selected', false);

    $primary = GoogleToken::primary();
    $this->deleteJson("/mobile/google/accounts/{$primary?->id}", [], $this->auth)->assertUnprocessable();
    $this->deleteJson("/mobile/google/accounts/{$work->id}", [], $this->auth)->assertOk();

    expect(GoogleToken::query()->pluck('email')->all())->toBe(['me@gmail.com'])
        ->and(GoogleCalendar::query()->where('google_token_id', $work->id)->count())->toBe(0);
});

it('needs a device token for everything but the browser steps', function () {
    $this->postJson('/mobile/google/link')->assertUnauthorized();
    $this->getJson('/mobile/google/accounts')->assertUnauthorized();
});

it('reads every selected calendar, merged by start, with ids that cannot collide', function () {
    $me = GoogleToken::create(['user_id' => $this->owner->id, 'email' => 'me@gmail.com', 'is_primary' => true, 'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => now()->addHour(), 'scopes' => []]);
    $work = GoogleToken::create(['user_id' => $this->owner->id, 'email' => 'work@company.com', 'is_primary' => false, 'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => now()->addHour(), 'scopes' => []]);
    GoogleCalendar::create(['google_token_id' => $me->id, 'calendar_id' => 'me@gmail.com', 'summary' => 'Yo', 'is_primary' => true, 'selected' => true]);
    GoogleCalendar::create(['google_token_id' => $work->id, 'calendar_id' => 'work@company.com', 'summary' => 'Trabajo', 'is_primary' => true, 'selected' => true]);
    GoogleCalendar::create(['google_token_id' => $work->id, 'calendar_id' => 'hidden', 'summary' => 'Oculto', 'is_primary' => false, 'selected' => false]);
    GoogleCalendar::create(['google_token_id' => $work->id, 'calendar_id' => 'broken', 'summary' => 'Roto', 'is_primary' => false, 'selected' => true]);

    $reader = new class(app(GoogleClientFactory::class)) extends ApiclientCalendarEventsReader
    {
        /** @var list<string> */
        public array $read = [];

        protected function list(?GoogleToken $account, string $calendarId, string $timeMinAtom, string $timeMaxAtom, int $maxResults): array
        {
            $this->read[] = $calendarId;
            if ($calendarId === 'broken') {
                throw new GoogleApiException('boom');
            }

            $event = fn (string $id, string $start): Event => new Event(['id' => $id, 'summary' => $id, 'start' => ['dateTime' => $start], 'end' => ['dateTime' => $start]]);

            return $calendarId === 'me@gmail.com'
                ? [$event('dentista', '2026-12-01T17:00:00+01:00')]
                : [$event('standup', '2026-12-01T09:30:00+01:00')];
        }
    };

    $events = $reader->eventsBetween('2026-12-01T00:00:00+01:00', '2026-12-02T00:00:00+01:00', 10);

    expect($reader->read)->toBe(['me@gmail.com', 'work@company.com', 'broken'])
        ->and(array_column($events, 'id'))->toBe(['work@company.com|standup', 'dentista']);
});
