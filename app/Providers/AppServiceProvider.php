<?php

namespace App\Providers;

use App\Approvals\ApprovalGate;
use App\Models\Workflow;
use App\Observations\CollectorRegistry;
use App\Observations\Collectors\CalendarCollector;
use App\Observations\Collectors\ConversationCollector;
use App\Observations\Collectors\GmailCollector;
use App\Reminders\EventClassifier;
use App\Reminders\ModelEventClassifier;
use App\Reminders\RuleBasedEventClassifier;
use App\Routing\DecisionEngine;
use App\Routing\HttpLayaDecisionEngine;
use App\Services\Brain\ChatModel;
use App\Services\Brain\LlamaServerChatClient;
use App\Services\Geocoding\ForwardGeocoder;
use App\Services\Geocoding\NominatimReverseGeocoder;
use App\Services\Geocoding\NullReverseGeocoder;
use App\Services\Geocoding\ReverseGeocoder;
use App\Services\Gmail\ApiclientGmailMessagesReader;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Google\ApiclientCalendarEventsReader;
use App\Services\Google\ApiclientCalendarEventsWriter;
use App\Services\Google\ApiclientCalendarListReader;
use App\Services\Google\ApiclientGoogleOAuthClient;
use App\Services\Google\CalendarEventsReader;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Google\CalendarListReader;
use App\Services\Google\GoogleOAuthClient;
use App\Services\Ollama\EmbeddingProvider;
use App\Services\Ollama\OllamaClient;
use App\Services\Ollama\OllamaEmbedClient;
use App\Services\Opencode\HttpOpencodeStatusReader;
use App\Services\Opencode\OpencodeStatusReader;
use App\Services\Push\NtfyPushChannel;
use App\Services\Push\NullPushChannel;
use App\Services\Push\PushChannel;
use App\Services\Speech\LlamaServerTextToSpeech;
use App\Services\Speech\SpeechToText;
use App\Services\Speech\TextToSpeech;
use App\Services\Speech\WhisperCppSpeechToText;
use App\Services\Web\Ddg\DdgInstantAnswerReader;
use App\Services\Web\FallbackWebKnowledgeReader;
use App\Services\Web\WebKnowledgeReader;
use App\Services\Web\Wikipedia\WikipediaReader;
use App\Tools\AprobarPlan;
use App\Tools\BuscarCorreos;
use App\Tools\BuscarNotas;
use App\Tools\BuscarWeb;
use App\Tools\ConfigurarAvisos;
use App\Tools\ConfirmarAccion;
use App\Tools\ConsultarEstadoOpencode;
use App\Tools\CrearEvento;
use App\Tools\DondeEstuve;
use App\Tools\Dummy\CalculateSum;
use App\Tools\Dummy\GetCurrentTime;
use App\Tools\Dummy\GetWeatherMock;
use App\Tools\ExtraerTrackingAmazon;
use App\Tools\GuardarFlujo;
use App\Tools\GuardarNota;
use App\Tools\LeerCorreo;
use App\Tools\ListarEventosCalendario;
use App\Tools\NombrarLugar;
use App\Tools\PlanificarFlujo;
use App\Tools\PlanificarRuta;
use App\Tools\RecordarPreferencia;
use App\Tools\ToolRegistry;
use App\Transit\NullTripPlanner;
use App\Transit\OtpTripPlanner;
use App\Transit\TripPlanner;
use App\Workflows\WorkflowTool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class, function (): ToolRegistry {
            $registry = new ToolRegistry;
            $registry->register(new GetCurrentTime);
            $registry->register(new CalculateSum);
            $registry->register(new GetWeatherMock);
            $registry->register($this->app->make(ListarEventosCalendario::class));
            $registry->register($this->app->make(BuscarCorreos::class));
            $registry->register($this->app->make(LeerCorreo::class));
            $registry->register($this->app->make(ExtraerTrackingAmazon::class));
            $registry->register($this->app->make(BuscarWeb::class));
            $registry->register($this->app->make(RecordarPreferencia::class));
            $registry->register($this->app->make(BuscarNotas::class));
            $registry->register($this->app->make(GuardarNota::class));
            $registry->register($this->app->make(ConsultarEstadoOpencode::class));
            $registry->register($this->app->make(ConfigurarAvisos::class));
            $registry->register($this->app->make(DondeEstuve::class));
            $registry->register($this->app->make(NombrarLugar::class));
            $registry->register($this->app->make(CrearEvento::class));
            $registry->register($this->app->make(ConfirmarAccion::class));
            $registry->register($this->app->make(PlanificarRuta::class));
            $registry->register($this->app->make(GuardarFlujo::class));
            $registry->register($this->app->make(PlanificarFlujo::class));
            $registry->register($this->app->make(AprobarPlan::class));

            // Saved workflows, each one a tool (most used first, capped so the
            // tool list stays small for the local model).
            try {
                $workflows = Workflow::query()->where('status', Workflow::ACTIVE)
                    ->orderByDesc('runs')->orderByDesc('id')
                    ->limit((int) config('workflows.max_tools', 8))->get();

                foreach ($workflows as $workflow) {
                    $registry->register(new WorkflowTool($workflow));
                }
            } catch (\Throwable) {
                // No database yet (fresh install, before migrations).
            }

            return $registry;
        });

        // Life-log collectors run by the RunCollectors sweep and
        // `php artisan observations:collect`.
        $this->app->singleton(CollectorRegistry::class, function (): CollectorRegistry {
            $registry = new CollectorRegistry;
            $registry->register($this->app->make(CalendarCollector::class));
            $registry->register($this->app->make(ConversationCollector::class));
            $registry->register($this->app->make(GmailCollector::class));

            return $registry;
        });

        // Brain seam: llama-server (docker/models, via the loopback gateway) or
        // Ollama. Both use Laravel Http, so Http::fake intercepts either.
        $this->app->bind(ChatModel::class, fn (): ChatModel => match (config('brain.driver')) {
            'ollama' => $this->app->make(OllamaClient::class),
            default => $this->app->make(LlamaServerChatClient::class),
        });

        // Vendor seam: tests bind fakes here (Http::fake cannot intercept
        // google/apiclient's internal Guzzle).
        $this->app->bind(GoogleOAuthClient::class, ApiclientGoogleOAuthClient::class);

        // Vendor seam: tests bind fakes here (apiclient Guzzle bypasses Http::fake).
        $this->app->bind(CalendarEventsReader::class, ApiclientCalendarEventsReader::class);
        // Calendar list per Google account (the phone picks which ones Skynet reads).
        $this->app->bind(CalendarListReader::class, ApiclientCalendarListReader::class);
        $this->app->bind(GmailMessagesReader::class, ApiclientGmailMessagesReader::class);
        $this->app->bind(CalendarEventsWriter::class, ApiclientCalendarEventsWriter::class);

        // One gate per request, so the turn marker set by the orchestrator is
        // the one confirmar_accion checks.
        $this->app->singleton(ApprovalGate::class);

        // Web seam: plain Laravel Http (Http::fake intercepts directly). Bound
        // via a factory closure so the composite's two WebKnowledgeReader deps
        // resolve to the concrete leaf adapters, not back to the interface.
        $this->app->bind(WebKnowledgeReader::class, function (): WebKnowledgeReader {
            return new FallbackWebKnowledgeReader(
                new DdgInstantAnswerReader,
                new WikipediaReader,
            );
        });

        // Embedding seam: Ollama /api/embed is plain Laravel Http, so tests
        // bind FakeEmbeddingProvider here for zero-egress offline runs.
        $this->app->bind(EmbeddingProvider::class, OllamaEmbedClient::class);

        // OpenCode seam: local http via Laravel Http -> Http::fake intercepts
        // directly, so tests bind fakes here (no apiclient Guzzle bypass).
        $this->app->bind(OpencodeStatusReader::class, HttpOpencodeStatusReader::class);

        // Decision seam: Laya (laya-serve in docker/models, via the loopback
        // gateway) picks the tools for each turn. Plain Laravel Http; tests
        // bind FakeDecisionEngine.
        $this->app->bind(DecisionEngine::class, HttpLayaDecisionEngine::class);

        // Speech seams: whisper.cpp STT and llama-server TTS in docker/models,
        // via the loopback gateway. Plain Laravel Http, so Http::fake works;
        // tests bind FakeSpeechToText / FakeTextToSpeech.
        $this->app->bind(SpeechToText::class, WhisperCppSpeechToText::class);
        $this->app->bind(TextToSpeech::class, LlamaServerTextToSpeech::class);

        // Reminder classification: keyword rules, optionally refined by the
        // local brain for events the rules don't recognise.
        $this->app->bind(EventClassifier::class, fn (): EventClassifier => match (config('reminders.classifier')) {
            'model' => $this->app->make(ModelEventClassifier::class),
            default => $this->app->make(RuleBasedEventClassifier::class),
        });

        // Geocoding seam: local Nominatim when configured, else places stay
        // unnamed. Plain Laravel Http; tests use Http::fake or the null one.
        $this->app->bind(ReverseGeocoder::class, fn (): ReverseGeocoder => (string) config('location.nominatim.base_url') !== ''
            ? $this->app->make(NominatimReverseGeocoder::class)
            : $this->app->make(NullReverseGeocoder::class));
        $this->app->bind(ForwardGeocoder::class, fn (): ForwardGeocoder => (string) config('location.nominatim.base_url') !== ''
            ? $this->app->make(NominatimReverseGeocoder::class)
            : $this->app->make(NullReverseGeocoder::class));

        // Transit seam: local OpenTripPlanner when configured; otherwise
        // estimates come from learned trip times. Plain Laravel Http.
        $this->app->bind(TripPlanner::class, fn (): TripPlanner => (string) config('transit.otp.base_url') !== ''
            ? $this->app->make(OtpTripPlanner::class)
            : $this->app->make(NullTripPlanner::class));

        // Push seam: self-hosted ntfy, or off. Plain Laravel Http, so Http::fake
        // works; tests bind FakePushChannel.
        $this->app->bind(PushChannel::class, fn (): PushChannel => match (config('push.driver')) {
            'ntfy' => $this->app->make(NtfyPushChannel::class),
            default => $this->app->make(NullPushChannel::class),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // The dev database holds the real life log until the home server
        // exists, so destructive migrate commands are blocked by default.
        DB::prohibitDestructiveCommands(
            app()->isProduction() || (bool) config('observations.prohibit_destructive_commands'),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
