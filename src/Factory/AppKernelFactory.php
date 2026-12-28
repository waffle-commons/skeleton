<?php

declare(strict_types=1);

namespace App\Factory;

use App\Discovery\EventListenerDiscovery;
use App\Exception\InsecureSessionCookieException;
use App\Kernel;
use PDO;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Waffle\Commons\Async\DeferredTaskRunner;
use Waffle\Commons\Auth\AuthenticationBridge;
use Waffle\Commons\Auth\Authenticator\AssertionAuthenticator;
use Waffle\Commons\Auth\Authenticator\JwtAuthenticator;
use Waffle\Commons\Auth\Client\AuthenticatedSettlingClient;
use Waffle\Commons\Auth\Credential\AssertionCredentialsProvider;
use Waffle\Commons\Auth\Jwt\JwtConfig;
use Waffle\Commons\Auth\Jwt\JwtValidator;
use Waffle\Commons\Auth\Jwt\Key\StaticKeyResolver;
use Waffle\Commons\Auth\Middleware\AuthenticationMiddleware;
use Waffle\Commons\Auth\SecurityContext;
use Waffle\Commons\Auth\Uab\AuthBridgeSigner;
use Waffle\Commons\Auth\Uab\AuthBridgeVerifier;
use Waffle\Commons\Cache\Factory\CacheFactory;
use Waffle\Commons\Config\Config;
use Waffle\Commons\Config\DotEnv;
use Waffle\Commons\Config\Exception\InvalidConfigurationException;
use Waffle\Commons\Container\Container;
use Waffle\Commons\Contracts\Async\TaskRunnerInterface;
use Waffle\Commons\Contracts\Auth\AuthenticationBridgeInterface;
use Waffle\Commons\Contracts\Auth\AuthenticatorInterface;
use Waffle\Commons\Contracts\Auth\SecurityContextInterface;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Constant as CacheConstant;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Contracts\Container\ContainerInterface;
use Waffle\Commons\Contracts\Core\KernelInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionPoolInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\Contracts\Data\Migration\MigrationRunnerInterface;
use Waffle\Commons\Contracts\Enum\Failsafe;
use Waffle\Commons\Contracts\Handler\ArgumentResolverInterface;
use Waffle\Commons\Contracts\Security\Csrf\CsrfTokenManagerInterface;
use Waffle\Commons\Contracts\Service\ReflectionServiceInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Contracts\Telemetry\NullTextMapPropagator;
use Waffle\Commons\Contracts\Telemetry\NullTracer;
use Waffle\Commons\Contracts\Telemetry\TracerInterface;
use Waffle\Commons\Contracts\Validation\ValidatorInterface;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Data\Middleware\TransactionIsolationMiddleware;
use Waffle\Commons\Data\Migration\MigrationRunner;
use Waffle\Commons\ErrorHandler\Middleware\ErrorHandlerMiddleware;
use Waffle\Commons\ErrorHandler\Renderer\JsonErrorRenderer;
use Waffle\Commons\EventDispatcher\Dispatcher\EventDispatcher;
use Waffle\Commons\EventDispatcher\Provider\ListenerProvider;
use Waffle\Commons\Http\Factory\RequestFactory;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\HttpClient\Client;
use Waffle\Commons\HttpClient\Resilience\CircuitObservers;
use Waffle\Commons\HttpClient\Security\SsrfGuard;
use Waffle\Commons\Log\Channel\LogChannel;
use Waffle\Commons\Log\StreamLogger;
use Waffle\Commons\Pipeline\CoreRoutingMiddleware;
use Waffle\Commons\Pipeline\Middleware\SecureHeadersMiddleware;
use Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware;
use Waffle\Commons\Pipeline\MiddlewareStack;
use Waffle\Commons\Routing\Router;
use Waffle\Commons\Runtime\Trace\ConnectionTracker;
use Waffle\Commons\Security\Container\SecureContainer;
use Waffle\Commons\Security\Cors\CorsPolicy;
use Waffle\Commons\Security\Csrf\CsrfTokenManager;
use Waffle\Commons\Security\Middleware\AnonymousSessionMiddleware;
use Waffle\Commons\Security\Middleware\CorsMiddleware;
use Waffle\Commons\Security\Middleware\CsrfMiddleware;
use Waffle\Commons\Security\Middleware\SecurityMiddleware;
use Waffle\Commons\Security\Security;
use Waffle\Commons\Telemetry\Cache\MeteredCache;
use Waffle\Commons\Telemetry\Metric\ApcuMetricStore;
use Waffle\Commons\Telemetry\Middleware\TracingMiddleware;
use Waffle\Commons\Utils\Validation\AssertValidator;
use Waffle\Event\Listener\DeferredTaskFlushListener;
use Waffle\Event\Listener\OrphanedConnectionListener;
use Waffle\Event\TerminateEvent;
use Waffle\Handler\ControllerArgumentResolver;
use Waffle\Handler\ControllerDispatcher;
use Waffle\Service\ReflectionService;

/**
 * Code d'assemblage : monte les composants de l'application.
 */
final class AppKernelFactory
{
    /** S-A02-08 : la clé qui force l'attribut Secure du cookie de session. */
    public const string SECURE_COOKIE_KEY = 'waffle.security.cookie.secure';

    /** Le cache `file` des passkeys quand celui de l'application est `array`, sous la racine ({@see self::passkeyCache()}). */
    private const string PASSKEY_DIRECTORY = 'var/cache/passkeys';

    /**
     * Construit le Kernel entièrement assemblé.
     */
    public static function create(string $env = Constant::ENV_PROD, bool $debug = false): KernelInterface
    {
        // FIX-01 #9 (Beta6 audit) : avortement fail-closed si la production et le
        // mode debug coïncident — même discipline que SecretFactory::csrf() /
        // SecretFactory::auth() ci-dessous. $debug fait fuiter des traces d'erreur
        // détaillées (JsonErrorRenderer) : jamais acceptable en production, même
        // par erreur de configuration (.env livre APP_DEBUG=true par défaut pour
        // le confort du développement local).
        self::assertNotDebugInProduction($env, $debug);

        // DIAG-03 (dev) : registre des connexions ouvertes à portée requête. Injecté
        // dans les propriétaires de connexions (pool PDO, Redis, flux) et inspecté
        // par OrphanedConnectionListener en fin de requête. Null en prod ⇒ aucun coût.
        $connectionTracker = $env === Constant::ENV_DEV ? new ConnectionTracker() : null;

        // 1. Instanciation du Container concret (paquet waffle-commons/container).
        // DIAG-02 (dev) : lock() refuse de démarrer si un service partagé garde un
        // état mutable sans implémenter ResettableInterface (scan worker-safety).
        $container = new Container(strictComplianceScan: $connectionTracker !== null);

        // 1-bis-2-3. Les factories PSR-17 + le traceur, la configuration.
        $http = self::registerHttpKit($container, $connectionTracker, $debug);
        $settings = self::loadSettings($container, $env, $debug);
        $config = $settings->config;
        $httpClient = self::buildHttpClient($container, $config, $http);

        // 3-bis. Pont d'Authentification Universel (RFC-021, paquet waffle-commons/auth) :
        // schémas entrants, câblés dans une fabrique dédiée. Le secret est résolu ici
        // une seule fois : il sert aussi à la propagation sortante (étape 4-bis). Il ne signe
        // rien lui-même : chaque usage reçoit sa clé dérivée (S-A04-03, SecretFactory::authKeys()).
        $authKeys = SecretFactory::authKeys($config, $env, self::securityLogger());
        // Le même jeu de clés sert au contrôleur de démonstration, par injection : résolu
        // une fois au démarrage, jamais tiré à nouveau à chaque requête (S-A04-03).
        $container->set(AuthKeys::class, $authKeys);

        // 3-ter. Cache PSR-16 (RFC-013), pool de connexions + migration runner (RFC-022).
        //     Construits avant le pont : le magasin de défis WebAuthn vit dans le cache
        //     partagé. Ils ne dépendent que de la configuration et du traceur de connexions.
        $connectionPool = self::buildConnectionPool($config, $connectionTracker);
        $rawCache = self::registerDataServices(
            $container,
            $settings->root,
            $config,
            $connectionPool,
            $connectionTracker,
        );

        $passkeyCache = self::passkeyCache($settings->root, $config, $rawCache, $env);
        [$authBridge, $authenticators] = self::wireUniversalAuthBridge(
            $container,
            $config,
            $authKeys,
            $passkeyCache,
            $env,
        );

        // 3. Instanciation de Security (paquet waffle-commons/security).
        $security = new Security($config);

        // 4. Décoration du container par le SecureContainer (secureContainer()).
        $securityContext = self::securityContext($container);
        $secureContainer = self::secureContainer($container, $security, $securityContext);

        // 4-bis. Propagation sortante (RFC-021 §4.7) : le client PSR-18 est décoré —
        // toute requête vers un hôte de `waffle.auth.assert_hosts` porte l'assertion
        // signée quand une identité est active. La variante « settling » garde un lot
        // concurrent sous les décorateurs de résilience (RFC-024 §3.3).
        $authenticatedClient = self::buildAuthenticatedClient($config, $securityContext, $authKeys, $httpClient);

        // 5. Instanciation des middlewares du pipeline : gestion d'erreurs d'abord.
        $errorHandler = new ErrorHandlerMiddleware(
            renderer: new JsonErrorRenderer($http->responseFactory, $debug),
            logger: LoggerFactory::create(),
        );
        $stack = self::newStack($http, $errorHandler, $debug);

        // 5t. Télémétrie (AXE 5 / OBS-02) — endpoint /waffle-metrics + métriques de
        //     requête. Compteurs en mémoire partagée APCu (jamais sur le tas worker) ;
        //     repli no-op (NullMetricsRegistry) sans APCu. Placé tôt : /waffle-metrics répond
        //     avant le pipeline applicatif et applique sa propre sécurité fail-closed, réglée
        //     par `waffle.telemetry.metrics.*` (S-A01-08) : le jeton porteur ou une adresse de
        //     la liste, rien par défaut (MetricsFactory). Une requête refusée continue vers
        //     l'application, qui lui répond comme à un chemin inconnu. Le
        //     TracingMiddleware ouvre le span serveur racine (extraction du `traceparent`
        //     entrant) et compte requêtes + durées (no-op tant que le tracer est le NullTracer).
        $metricStore = MetricsFactory::store();
        $metricsRegistry = MetricsFactory::registry($metricStore);
        $container->set(MetricsRegistryInterface::class, $metricsRegistry);

        // 5u. Le cache PSR-16 et le pool (construits à l'étape 3-ter) servent les
        //     sondes de disponibilité (5w) et le routeur.

        // 5v. AXE 5 / OBS-02 : décorateur cache-hit-ratio — enveloppe le cache partagé
        //     pour alimenter `waffle_cache_hits_total` / `_misses_total` dans le registre
        //     APCu (jamais sur le tas worker), exposés via /waffle-metrics. Réenregistré
        //     dans le conteneur : Router et tout consommateur reçoivent la version mesurée.
        $container->set(CacheInterface::class, new MeteredCache($rawCache, $metricsRegistry));

        $assembly = new KernelAssembly($settings, $container, $http, $securityContext, $metricsRegistry);
        self::mountObservability($assembly, $stack, $connectionPool, $rawCache, $metricStore);
        self::mountEdge($assembly, $stack, $errorHandler, $authBridge, $authenticators);

        // 5b. Mise en place du dispatcher d'événements et de ses listeners découverts.
        $listenerProvider = self::discoverListeners($settings, $container);
        $eventDispatcher = new EventDispatcher($listenerProvider);

        // 6. Logger du kernel. Le kernel lui-même est construit plus bas (étape 9),
        //    une fois tous ses collaborateurs prêts — injection par constructeur (ARCH-03).
        //    Chaque journal de l'application passe par LoggerFactory (WAFFLE_LOG_STREAM).
        $kernelLogger = LoggerFactory::create(LogChannel::CORE);

        // 6-net. Résilience sortante (NET-02/03, RFC-024 §3.3) : les clients sortants
        //     enregistrés sont RetryingClient(CircuitBreakerClient(…)) — reprises bornées
        //     des méthodes idempotentes, disjoncteur par origine dont l'état vit dans
        //     Redis. Ses transitions partent en événements PSR-14 (CircuitStateChanged)
        //     et en métriques (/waffle-metrics) : il lui faut le dispatcher et le
        //     registre, d'où sa place ici. Les identifiants restent sous les reprises,
        //     réappliqués à chaque tentative.
        HttpClientFactory::register(
            $container,
            $config,
            $httpClient,
            $authenticatedClient,
            new CircuitObservers($eventDispatcher, $metricsRegistry, $kernelLogger),
        );

        // 6-reactive, 6-async, DIAG-03 : les listeners de fin de requête.
        self::registerFinishRequestListeners($container, $listenerProvider, $kernelLogger, $connectionTracker);

        // 6a. Câblage découplé du trio terminal (Beta 2 — Phase 4).
        // La factory ne construit plus les services à la main : elle déclare des
        // définitions dans le Container, et AbstractKernel::handle() les résout
        // à la volée via le standard PSR-11 (Container::build() invoque chaque
        // Closure avec lui-même en argument, cf. container/src/Container.php).
        // Le dispatcher d'événements est capturé dans la closure pour rester
        // injecté sans dépendre d'un slot supplémentaire dans le conteneur.
        self::registerTerminalHandlers($container, $eventDispatcher);

        // 8. Le routeur et l'application derrière lui (mountApplication()).
        self::mountApplication($assembly, $stack, $secureContainer, $connectionPool);

        // 9. Construction du Kernel par injection de constructeur (ARCH-03) : tous les
        //    collaborateurs requis sont prêts (config, conteneur sécurisé, sécurité,
        //    pile de middlewares, dispatcher) — plus de setters ni d'objet à moitié construit.
        $kernel = new Kernel(
            config: $config,
            container: $secureContainer,
            security: $security,
            middlewareStack: $stack,
            logger: $kernelLogger,
        );
        // L'event dispatcher est le SEUL collaborateur optionnel (les hooks de cycle
        // de vie sont inertes sans lui) — câblé via le setter dédié au boot (ARCH-03).
        $kernel->setEventDispatcher($eventDispatcher);

        return $kernel;
    }

    /**
     * Le registre de connexions (dev), les factories PSR-17 et le traceur, enregistrés
     * dans le conteneur.
     */
    private static function registerHttpKit(
        Container $container,
        ?ConnectionTracker $connectionTracker,
        bool $debug,
    ): HttpKit {
        // Tracer enregistré comme service partagé ⇒ vidé à chaque boucle worker par
        // Container::reset() (ResettableInterface), jamais propagé entre requêtes.
        if ($connectionTracker !== null) {
            $container->set(ConnectionTrackerInterface::class, $connectionTracker);
        }

        // Enregistrement de la factory PSR-17 (requise par les contrôleurs ET l'ErrorHandler).
        $responseFactory = new ResponseFactory();
        $container->set(ResponseFactoryInterface::class, $responseFactory);

        // Enregistrement de la factory PSR-17 (requise par le client HTTP).
        $streamFactory = new StreamFactory($connectionTracker);
        $container->set(StreamFactoryInterface::class, $streamFactory);

        // Enregistrement de la factory PSR-17 des requêtes serveur (CARRY-04) : le pont
        // de test waffle-commons/testing construit ses requêtes avec elle et la factory
        // de flux ci-dessus, sans importer le composant http.
        $container->set(ServerRequestFactoryInterface::class, new ServerRequestFactory());

        // Traçage distribué (AXE 5 / OBS-01) : NullTracer + propagateur W3C no-op par
        // défaut (surcoût ~0, aucun en-tête de trace émis). Le pont OpenTelemetry
        // (paquet waffle-commons/telemetry-otel) est OPT-IN : ajoutez-le en dépendance
        // puis remplacez ces no-op par OtelTracerFactory::console(...) + un
        // W3CTraceContextPropagator (cf. l'app workspace pour le câblage complet,
        // amont → aval, et la démo de propagation `traceparent` inter-services).
        // Enregistré comme service partagé : injecté dans les contrôleurs ET réutilisé
        // par le client HTTP + le TracingMiddleware (une seule trace de bout en bout).
        // [DXP-01] En debug, le traceur compte aussi les requêtes en base (ProfilerFactory).
        $tracer = ProfilerFactory::tracer(new NullTracer(), $debug);
        $container->set(TracerInterface::class, $tracer);

        return new HttpKit($responseFactory, $streamFactory, $tracer, new NullTextMapPropagator());
    }

    /**
     * 2-3. Le registre d'environnement, la configuration, les hôtes de confiance et
     * le gestionnaire CSRF.
     */
    private static function loadSettings(Container $container, string $env, bool $debug): KernelSettings
    {
        /** @var string $root */
        $root = APP_ROOT;

        // 2. Construction du registre d'environnement à partir des fichiers .env
        //    et de l'environnement processus (durcissement Beta-1 : DotEnv ne mute
        //    plus l'environnement PHP global ; on le fusionne ici avec l'env vivant
        //    du processus. L'env processus l'emporte en cas de conflit, ce qui
        //    permet aux valeurs Docker/K8s d'écraser les défauts du .env).
        $envRegistry = array_merge(new DotEnv($root)->load(), getenv());

        // 3. Instanciation de la Config concrète (paquet waffle-commons/config), avec
        //    son repli fail-closed (loadConfig()).
        $config = self::loadConfig($env, $root . DIRECTORY_SEPARATOR . APP_CONFIG, $envRegistry);
        // Exposée dans le conteneur pour l'injection dans les contrôleurs
        // (ex. AuthDemoController) via le résolveur d'arguments PSR-11.
        $container->set(ConfigInterface::class, $config);

        // SEC-01 (Beta-1, option C) : gestionnaire CSRF sans état, basé sur un HMAC
        // lié à un SID anonyme par navigateur. La clé est WAFFLE_CSRF_SECRET, ou à
        // défaut dérive d'APP_SECRET (SecretFactory::csrf()) ; sans l'un ni l'autre,
        // la production refuse de démarrer.
        $container->set(
            CsrfTokenManagerInterface::class,
            new CsrfTokenManager(secret: SecretFactory::csrf($config, $env, self::securityLogger())),
        );

        // STAB-01 (Beta-1) : plus de GlobalsFactory statique — WaffleRuntime construit
        // sa propre instance par processus. L'enforcement des hôtes de confiance vit
        // dans TrustedHostMiddleware (RFC-003 §3.2).
        return new KernelSettings($env, $debug, $root, $config, self::trustedHosts($config, $envRegistry));
    }

    /**
     * Client HTTP PSR-18 brut (paquet waffle-commons/http-client). Il n'est PAS
     * enregistré tel quel : il sert de transport au décorateur
     * AuthenticatedSettlingClient du pont d'authentification (RFC-021 §4.7), puis
     * les deux sont enveloppés des décorateurs de résilience (étape 6-net) et
     * enregistrés sous ClientInterface et ConcurrentClientInterface — ainsi tout
     * consommateur hérite des reprises, du disjoncteur et de la propagation
     * d'assertion sortante.
     */
    private static function buildHttpClient(Container $container, Config $config, HttpKit $http): Client
    {
        // Durci SEC-02 : un SsrfGuard résout et épingle chaque hôte sortant
        // (CURLOPT_RESOLVE anti-rebinding) et refuse toute adresse privée /
        // loopback / réservée. `waffle.security.ssrf.allowed_hosts` exempte les
        // backends internes de confiance (noms exacts ou CIDR ; vide ⇒ strict).
        $ssrfAllowedHosts = ConfigList::strings($config, 'waffle.security.ssrf.allowed_hosts');

        // ASYNC-02 : le même client implémente ConcurrentClientInterface (fan-out
        // sortant en parallèle), exposé sous ce contrat à l'étape 6-net pour que les
        // consommateurs (ConcurrentDemoController) en dépendent sans le concret ;
        // une RequestFactory PSR-17 est fournie pour construire le lot de requêtes.
        $container->set(RequestFactoryInterface::class, new RequestFactory());

        // Le traceur + le propagateur W3C sont passés au client : chaque requête
        // sortante porte alors le `traceparent` de la trace active (no-op par défaut ;
        // actif dès que le pont OTel est branché). SEC-02 SSRF reste en amont.
        // Les délais de transfert (NET-02) viennent de `waffle.http_client.resilience.*` :
        // jamais infinis, bornés par le contrat TimeoutPolicy.
        return new Client(
            $http->responseFactory,
            $http->streamFactory,
            new SsrfGuard(allowedHosts: $ssrfAllowedHosts),
            $http->tracer,
            $http->propagator,
        )->withTimeouts(HttpClientFactory::timeouts($config));
    }

    /**
     * Le SecurityContext enregistré par le pont d'authentification.
     *
     * @throws RuntimeException Le pont ne l'a pas enregistré.
     */
    private static function securityContext(Container $container): SecurityContextInterface
    {
        $securityContext = $container->get(SecurityContextInterface::class);
        if (!$securityContext instanceof SecurityContextInterface) {
            throw new RuntimeException('Le contexte de sécurité manque au conteneur.');
        }

        return $securityContext;
    }

    /**
     * 4. Décoration du container par le SecureContainer. Le SecurityContext
     * (alimenté par le pont d'authentification) est injecté pour que les voters
     * #[Voter] reçoivent l'identité authentifiée (AUTHZ-01).
     */
    private static function secureContainer(
        Container $container,
        Security $security,
        SecurityContextInterface $securityContext,
    ): SecureContainer {
        // SEC-05 : le SecureContainer accepte un SubjectResolverInterface optionnel
        // (résolution paresseuse, conditionnée aux voters, fail-closed). Le squelette
        // ne câble AUCUN résolveur par défaut : vos voters reçoivent la requête
        // PSR-7 tant que vous n'avez pas implémenté votre propre résolveur qui
        // hydrate une entité métier (voir l'exemple commenté ci-dessous et
        // `App\Security\RouteParamSubjectResolver`).
        //     subjectResolver: new \App\Security\RouteParamSubjectResolver(),
        return new SecureContainer($container, $security, $securityContext);
    }

    /**
     * 5. La pile de middlewares, avec la gestion d'erreurs à l'extérieur.
     */
    private static function newStack(HttpKit $http, ErrorHandlerMiddleware $errorHandler, bool $debug): MiddlewareStack
    {
        $stack = new MiddlewareStack();

        // PREPEND-é pour capter les erreurs de tous les middlewares suivants (Routing,
        // Security, Dispatcher).
        $stack->prepend(middleware: $errorHandler);
        // [DXP-01] En-têtes du profileur, en debug seulement, devant le gestionnaire d'erreurs.
        ProfilerFactory::register($stack, $http->tracer, $debug);
        // En-têtes sécurisés, le plus à l'extérieur : les réponses que bâtit le
        // gestionnaire d'erreurs (400 d'hôte, 401, 404, 429, 500…) les portent aussi.
        $stack->prepend(middleware: new SecureHeadersMiddleware());

        return $stack;
    }

    /**
     * 5b. Le fournisseur de listeners et l'auto-découverte du dossier EventListener,
     * résolu sous la racine de l'application comme controllers et services : un
     * chemin relatif laissé tel quel dépendrait du répertoire courant du worker.
     */
    private static function discoverListeners(KernelSettings $settings, ContainerInterface $container): ListenerProvider
    {
        $listenerProvider = new ListenerProvider();
        $eventListenersPath = $settings->config->getString('waffle.paths.event_listeners');
        if (is_string($eventListenersPath)) {
            EventListenerDiscovery::discover(
                $listenerProvider,
                $container,
                $settings->root . DIRECTORY_SEPARATOR . $eventListenersPath,
            );
        }

        return $listenerProvider;
    }

    /**
     * 6-async (ASYNC-01) : service et flush finish-request de la déferralisation,
     * enregistrés AVANT le diagnostic de connexions pour que le flush s'exécute en
     * premier. Le runner est le SEUL porteur d'état à portée requête de cet axe :
     * enregistré dans le conteneur, il est vidé par Container::reset() à chaque
     * boucle worker (ResettableInterface).
     */
    private static function registerFinishRequestListeners(
        Container $container,
        ListenerProvider $listenerProvider,
        LoggerInterface $kernelLogger,
        ?ConnectionTracker $connectionTracker,
    ): void {
        self::registerDeferredTasks($container, $listenerProvider, $kernelLogger);

        // DIAG-03 (dev) : alerte de fin de requête sur les connexions non libérées.
        // Sur TerminateEvent (après émission de la réponse), le listener inspecte le
        // tracer : un handle PDO encore emprunté ⇒ warning (fuite probable en worker) ;
        // une connexion Redis persistante ou un flux ouvert ⇒ info (visibilité).
        if ($connectionTracker !== null) {
            $listenerProvider->addListener(
                TerminateEvent::class,
                new OrphanedConnectionListener($connectionTracker, $kernelLogger),
            );
        }
    }

    /**
     * La configuration (paquet waffle-commons/config). FIX-01 (Beta6 audit) : une
     * config malformée ne doit pas traverser le boot du kernel sans être rattrapée.
     *
     * @param array<string, string> $envRegistry
     *
     * @throws RuntimeException Une configuration invalide en production.
     */
    private static function loadConfig(string $env, string $rootConfig, array $envRegistry): Config
    {
        // FIX-01 (Beta6 audit) : une config malformée ne doit pas traverser le
        // boot du kernel sans être rattrapée — l'ErrorHandlerMiddleware n'existe
        // pas encore à ce stade du pipeline. On retente avec Failsafe::ENABLED
        // (défauts minimaux sûrs) pour que le boot aboutisse et que l'app puisse
        // au moins démarrer et journaliser le vrai problème, plutôt que le worker
        // ne meure sur une exception non gérée.
        try {
            return new Config(configDir: $rootConfig, environment: $env, env: $envRegistry);
        } catch (InvalidConfigurationException $e) {
            // FAIL CLOSED IN PRODUCTION. Failsafe::ENABLED discards the ENTIRE
            // configuration, which includes `trusted_hosts`, the CORS allow-list,
            // the SecureContainer level and the CSRF/auth secrets — so booting a
            // production worker on defaults after a malformed YAML would silently
            // run a security-degraded application. That also re-opens exactly what
            // FIX-01 #12 closed when it stopped YamlParser swallowing this error.
            // Outside production the fallback stays: a developer wants the app to
            // start and tell them what is wrong, not a dead worker.
            LoggerFactory::create(LogChannel::CORE)->critical('Configuration failed to load.', [
                'exception' => $e->getMessage(),
                'env' => $env,
            ]);

            if (SecretFactory::isProduction($env)) {
                throw new RuntimeException(
                    'Configuration invalide en production : le démarrage est refusé (fail-closed). '
                    . 'Corrigez config/app.yaml — un repli sur les défauts désactiverait les hôtes de '
                    . 'confiance, la liste blanche CORS et le niveau de sécurité du SecureContainer.',
                    previous: $e,
                );
            }

            return new Config(
                configDir: $rootConfig,
                environment: $env,
                failsafe: Failsafe::ENABLED,
                env: $envRegistry,
            );
        }
    }

    /**
     * Les hôtes de confiance : `waffle.trusted_hosts`, ou la surcharge TRUSTED_HOSTS.
     *
     * @param array<string, string> $envRegistry
     *
     * @return list<string>
     */
    private static function trustedHosts(Config $config, array $envRegistry): array
    {
        // Surcharge par l'environnement : TRUSTED_HOSTS (liste d'hôtes séparés
        // par des virgules) permet à l'orchestrateur (Docker/K8s, harnais de
        // bench) de piloter l'allow-list sans toucher app.yaml — même flux que
        // les autres valeurs pilotées par l'env (le registre .env + process,
        // où le process l'emporte). Absente ou vide ⇒ défaut app.yaml préservé.
        $trustedHostsOverride = $envRegistry['TRUSTED_HOSTS'] ?? null;
        if (!is_string($trustedHostsOverride) || mb_trim($trustedHostsOverride) === '') {
            return ConfigList::strings($config, 'waffle.trusted_hosts');
        }

        return array_values(array_filter(
            array_map(mb_trim(...), explode(',', $trustedHostsOverride)),
            static fn(string $host): bool => $host !== '',
        ));
    }

    /**
     * 5t–5w. `/waffle-metrics`, le seau de `/readyz`, les sondes puis le traçage.
     */
    private static function mountObservability(
        KernelAssembly $a,
        MiddlewareStack $stack,
        PDOConnectionPool $pool,
        CacheInterface $rawCache,
        ?ApcuMetricStore $metricStore,
    ): void {
        // Le magasin APCu est exporté comme collecteur : `waffle_metrics_series_dropped_total`.
        $stack->add(middleware: MetricsFactory::middleware(
            $a->settings->config,
            $a->metrics,
            $metricStore,
            $a->http->responseFactory,
            $a->http->streamFactory,
        ));

        $securityLogger = self::securityLogger();

        // 5w-bis. Seau de /readyz (S-A02-09) : chaque sonde interroge la base, et
        //     RFC-023 interdit d'en cacher le résultat ; compté par instance et par IP,
        //     juste devant les sondes. Une panne de Redis le laisse toujours passer.
        $probeRateLimit = RateLimitFactory::probes(
            $a->settings->config,
            $a->securityContext,
            $a->http->responseFactory,
            $securityLogger,
            $a->metrics,
        );
        if ($probeRateLimit !== null) {
            $stack->add(middleware: $probeRateLimit);
        }

        // 5w. Sondes d'orchestrateur (OPS-01, RFC-023) — /healthz (vivacité) et /readyz
        //     (disponibilité). Avant le traçage : sondées toutes les quelques secondes,
        //     elles n'ouvrent pas de span et ne gonflent pas les métriques de requêtes ;
        //     elles exportent leurs propres durées. Avant TrustedHost : la sonde kubelet
        //     porte l'IP du pod en Host (RFC-023 §5.2). Le rapport détaillé suit la règle
        //     d'accès de /waffle-metrics.
        $stack->add(middleware: MetricsFactory::probes(
            $a->settings->config,
            HealthFactory::readiness($a->settings->config, $pool, $rawCache, $a->metrics),
            $a->http->responseFactory,
            $a->http->streamFactory,
            $a->metrics,
        ));
        $stack->add(middleware: new TracingMiddleware($a->http->tracer, $a->metrics, $a->http->propagator));
    }

    /**
     * 5a. Les barrières devant l'application : hôte, CORS, SID anonyme, limiteur
     * pré-authentification, pont d'authentification, limiteur post-authentification.
     *
     * @param list<AuthenticatorInterface> $authenticators Les schémas du pont.
     */
    private static function mountEdge(
        KernelAssembly $a,
        MiddlewareStack $stack,
        ErrorHandlerMiddleware $errorHandler,
        AuthenticationBridgeInterface $authBridge,
        array $authenticators,
    ): void {
        $securityLogger = self::securityLogger();

        // Le même gestionnaire d'erreurs, juste à l'intérieur du traçage : une exception de
        // l'application (400 d'hôte, 401, 403, 404, 422, 429…) y devient la réponse que reçoit
        // le client, et le TracingMiddleware compte ce statut. Sans lui, l'exception le
        // traverserait et serait comptée 500 dans waffle_http_requests_total (le statut se décide
        // dans le renderer). Celui du haut de pile garde les pannes des middlewares extérieurs.
        $stack->add(middleware: $errorHandler);

        // 5a. Allow-list des hôtes — première barrière exécutable du pipeline,
        // alimentée par `waffle.trusted_hosts` (app.yaml). Le gestionnaire d'erreurs
        // intérieur la précède, à dessein : il transforme un rejet d'hôte malformé en
        // réponse JSON 400 propre plutôt qu'en erreur fatale.
        // Ordre canonique : SecureHeaders → ErrorHandler → Metrics → RateLimit (sonde)
        // → Probe → Tracing → ErrorHandler → TrustedHost → Cors → AnonymousSession →
        // RefusedCredentials (pré-auth) → Authentication → RateLimit → Routing → Csrf →
        // Security → Transaction → Dispatcher. Hors développement, une liste vide refuse
        // le démarrage (S-A02-03).
        $stack->add(middleware: self::trustedHostMiddleware($a->settings->trustedHosts, $a->settings->env));

        // 5a-cors. CORS fail-closed (SEC-04) — doit précéder le routage pour
        // répondre au pré-vol OPTIONS avant le court-circuit OPTIONS du routeur.
        // Liste blanche d'origines vide par défaut ⇒ toute requête cross-origin
        // est refusée. Renseignez `waffle.security.cors.allowed_origins` (app.yaml).
        $corsOrigins = ConfigList::strings($a->settings->config, 'waffle.security.cors.allowed_origins');
        $stack->add(
            middleware: new CorsMiddleware(new CorsPolicy(allowedOrigins: $corsOrigins), $a->http->responseFactory),
        );

        // 5a-bis. SID anonyme par navigateur. Doit s'exécuter avant Csrf pour que
        // l'attribut SID soit déjà alimenté lors du binding HMAC (SEC-01). Le
        // SecurityContext est injecté pour la ROTATION du SID à l'authentification
        // (SEC-01 fixation de session) : un SID présenté avant login est régénéré.
        // ($a->securityContext est déjà résolu plus haut pour le SecureContainer.)
        // S-A02-08 : `waffle.security.cookie.secure` force l'attribut Secure du cookie,
        // même derrière un proxy qui termine TLS (la requête y arrive en http). Hors
        // développement, une valeur absente ou false refuse le démarrage.
        $stack->add(middleware: self::anonymousSessionMiddleware(
            $a->securityContext,
            $a->settings->config,
            $a->settings->env,
        ));

        // 5a-preauth. Limitation de débit pré-authentification : un identifiant refusé
        // lève avant le limiteur post-authentification (5a-ratelimit) ; ce seau-ci compte
        // donc les refus, par IP cliente, et arrête l'adresse qui en présente trop avant
        // que le suivant soit évalué. Un identifiant accepté n'y coûte rien.
        $preAuthRateLimit = RateLimitFactory::preAuthentication(
            $a->settings->config,
            $a->securityContext,
            $a->http->responseFactory,
            new RateLimitObservers($securityLogger, $a->metrics),
            $authenticators,
        );
        if ($preAuthRateLimit !== null) {
            $stack->add(middleware: $preAuthRateLimit);
        }

        // 5a-ter. Pont d'Authentification Universel (RFC-021 §3.2) : authentifie
        // la requête entrante (assertion de passerelle / Bearer JWT), alimente le
        // SecurityContext et publie l'identité vérifiée en attribut
        // `_auth_identity`. Identifiants invalides ⇒ 401/403 fail-closed (rendus
        // par l'ErrorHandler) ; identifiants absents ⇒ requête anonyme (l'ABAC
        // du composant security garde la décision d'accès). Son journal nomme le client
        // derrière les proxys de confiance, comme les limiteurs, Csrf et Security.
        $stack->add(
            middleware: new AuthenticationMiddleware(
                $authBridge,
                $securityLogger,
                RateLimitFactory::clientIp($a->settings->config),
            ),
        );

        // 5a-ratelimit. Limitation de débit (NET-01) : après l'authentification, pour
        // compter par sujet quand il est connu, par IP cliente sinon. Désactivable.
        // Une panne de Redis compte dans waffle_ratelimit_storage_errors_total (/waffle-metrics).
        $rateLimit = RateLimitFactory::middleware(
            $a->settings->config,
            $a->securityContext,
            $a->http->responseFactory,
            $securityLogger,
            $a->metrics,
        );
        if ($rateLimit !== null) {
            $stack->add(middleware: $rateLimit);
        }
    }

    /**
     * Le journal du canal SECURITY des limiteurs, d'AuthenticationMiddleware, de
     * CsrfMiddleware et de SecurityMiddleware : les échecs d'autorisation convergent vers
     * la même piste d'audit (IP + raison), au lieu de finir en CRITICAL non différencié
     * sur le canal générique app. Sans état : une instance par étape de montage.
     */
    private static function securityLogger(): StreamLogger
    {
        return LoggerFactory::create(LogChannel::SECURITY);
    }

    /**
     * 8. Le routeur, qui lit ses routes dans le code, puis Routing → Csrf → Security →
     * Transaction devant le dispatcher terminal.
     */
    private static function mountApplication(
        KernelAssembly $a,
        MiddlewareStack $stack,
        SecureContainer $secureContainer,
        PDOConnectionPool $pool,
    ): void {
        $controllersPath = $a->settings->config->getString(key: 'waffle.paths.controllers');
        if (!is_string($controllersPath)) {
            return;
        }

        $securityLogger = self::securityLogger();
        $csrfTokenManager = $a->container->get(CsrfTokenManagerInterface::class);
        if (!$csrfTokenManager instanceof CsrfTokenManagerInterface) {
            throw new RuntimeException('Le gestionnaire CSRF manque au conteneur.');
        }

        // Les routes WebAuthn que la configuration ferme sont retirées : toutes avec
        // `waffle.auth.webauthn.enabled: false`, l'enrôlement seul avec `registration: disabled`.
        $router = WebAuthnFactory::router(
            $a->settings->config,
            new Router($a->settings->root . DIRECTORY_SEPARATOR . $controllersPath)->boot(container: $secureContainer),
            $a->settings->env,
        );

        // Création du middleware de pont et ajout dans le stack.
        // Il relie le Router au pipeline.
        $routingMiddleware = new CoreRoutingMiddleware($router, $a->http->responseFactory);
        // Il relie le SecureMiddleware au pipeline. SEC-05 : la résolution du
        // sujet de décision vit désormais DANS le SecureContainer (injectée à
        // sa construction, paresseuse et conditionnée aux voters) — la
        // middleware se contente de déclencher l'analyse et de journaliser
        // les refus, y compris un échec fail-closed du résolveur.
        $clientIp = RateLimitFactory::clientIp($a->settings->config);
        $secureMiddleware = new SecurityMiddleware($secureContainer, $securityLogger, $clientIp);
        // [API-01] Documentation de développement (/_docs), en debug seulement, juste avant le routage.
        ApiDocsFactory::register(
            $stack,
            $router,
            $a->http->responseFactory,
            $a->http->streamFactory,
            $a->settings->debug,
        );
        $stack->add(middleware: $routingMiddleware);
        // Le CsrfMiddleware doit s'exécuter après Routing (il lit `_classname`
        // et `_method` pour repérer #[RequiresCsrfToken]) et avant Security.
        $stack->add(middleware: new CsrfMiddleware($csrfTokenManager, $securityLogger, $clientIp));
        $stack->add(middleware: $secureMiddleware);

        // DBAL-02 : isolation transactionnelle failsafe. APRÈS Security, AVANT
        // le dispatcher terminal : chaque requête d'écriture (POST/PUT/PATCH/
        // DELETE) est enveloppée dans UNE transaction sur une connexion épinglée
        // (affinité DBAL-01) ; commit au retour normal, rollback sur toute
        // exception non rattrapée — aucune écriture demi-appliquée ni verrou
        // fuité d'une itération worker à la suivante.
        $stack->add(middleware: new TransactionIsolationMiddleware($pool));
    }

    /**
     * Enregistre le trio terminal (ReflectionService + ArgumentResolver +
     * RequestHandler) sous forme de définitions paresseuses résolues à la volée
     * par le Container (PSR-11) ; le dispatcher d'événements est capturé dans la
     * closure du handler.
     */
    private static function registerTerminalHandlers(
        ContainerInterface $container,
        EventDispatcher $eventDispatcher,
    ): void {
        $container->set(ReflectionServiceInterface::class, new ReflectionService());
        // Validateur injectable et mockable (DX-05) : enveloppe la façade statique Assert.
        $container->set(ValidatorInterface::class, new AssertValidator());
        $container->set(ArgumentResolverInterface::class, static function (
            ContainerInterface $c,
        ): ArgumentResolverInterface {
            /** @var ReflectionServiceInterface $reflection */
            $reflection = $c->get(ReflectionServiceInterface::class);

            return new ControllerArgumentResolver($c, $reflection);
        });
        $container->set(RequestHandlerInterface::class, static function (ContainerInterface $c) use (
            $eventDispatcher,
        ): RequestHandlerInterface {
            /** @var ArgumentResolverInterface $resolver */
            $resolver = $c->get(ArgumentResolverInterface::class);

            return new ControllerDispatcher(container: $c, dispatcher: $eventDispatcher, argumentResolver: $resolver);
        });
    }

    /**
     * Enregistre le runner de tâches différées (ASYNC-01) sous TaskRunnerInterface
     * (Container::reset() le vide à chaque boucle worker : il implémente
     * ResettableInterface), puis son drain sur TerminateEvent.
     */
    private static function registerDeferredTasks(
        ContainerInterface $container,
        ListenerProvider $listenerProvider,
        LoggerInterface $logger,
    ): void {
        // ASYNC-01 : runner de tâches différées + drain finish-request. Budget par
        // défaut (64) ; logger pour l'isolation par tâche.
        $runner = new DeferredTaskRunner(budget: DeferredTaskRunner::DEFAULT_BUDGET, logger: $logger);
        $container->set(TaskRunnerInterface::class, $runner);
        $listenerProvider->addListener(TerminateEvent::class, new DeferredTaskFlushListener($runner, $logger));
    }

    /**
     * Construit le cache PSR-16 et enregistre le pool de connexions et le migration
     * runner ; retourne le cache brut. Le conteneur reçoit le cache une seule fois,
     * mesuré (étape 5v) : c'est cette version que le routeur et les services lisent.
     */
    private static function registerDataServices(
        ContainerInterface $container,
        string $root,
        Config $config,
        PDOConnectionPool $connectionPool,
        ?ConnectionTrackerInterface $tracker = null,
    ): CacheInterface {
        $cache = self::buildCache($root, $config, $tracker);

        $container->set(ConnectionPoolInterface::class, $connectionPool);
        // Contrat relationnel typé : les dépôts SQL s'injectent dessus pour un accès PDO typé.
        $container->set(RelationalConnectionPoolInterface::class, $connectionPool);
        $container->set(PDOConnectionPool::class, $connectionPool);

        $migrationRunner = new MigrationRunner(pool: $connectionPool, config: $config);
        $container->set(MigrationRunnerInterface::class, $migrationRunner);
        $container->set(MigrationRunner::class, $migrationRunner);

        return $cache;
    }

    /**
     * Le contrôle d'hôte (RFC-003 §3.2) : hors développement (`dev`, `test`), une liste
     * vide refuse le démarrage au lieu d'accepter tous les hôtes (S-A02-03).
     *
     * @param list<string> $trustedHosts
     *
     * @throws \Waffle\Commons\Pipeline\Exception\InvalidTrustedHostsException Une liste vide hors développement.
     */
    public static function trustedHostMiddleware(array $trustedHosts, string $env): TrustedHostMiddleware
    {
        return new TrustedHostMiddleware($trustedHosts, allowEmpty: !SecretFactory::isProduction($env));
    }

    /**
     * Le SID anonyme (SEC-01) et son cookie : `waffle.security.cookie.secure` lui pose
     * toujours l'attribut Secure. Hors développement (`dev`, `test`), une valeur absente
     * ou false refuse le démarrage (S-A02-08) : derrière un proxy qui termine TLS, la
     * requête arrive en http et le cookie partirait sans Secure.
     *
     * @throws InsecureSessionCookieException Une valeur absente ou false hors développement.
     */
    public static function anonymousSessionMiddleware(
        SecurityContextInterface $securityContext,
        ConfigInterface $config,
        string $env,
    ): AnonymousSessionMiddleware {
        $secure = $config->getBool(self::SECURE_COOKIE_KEY) ?? false;
        if (!$secure && SecretFactory::isProduction($env)) {
            throw InsecureSessionCookieException::forKey(self::SECURE_COOKIE_KEY);
        }

        return new AnonymousSessionMiddleware($securityContext, $secure);
    }

    /**
     * FIX-01 #9 (Beta6 audit) : refuse de démarrer si `$env` désigne la production
     * (tout autre nom que `dev` et `test`, {@see SecretFactory::isProduction()}) ET
     * que `$debug` est actif. Ni `AppKernelFactory::create()` ni ses appelants
     * (`public/index.php`) ne doivent JAMAIS laisser un déploiement réel tourner
     * avec le mode debug — c'est la fuite d'information la plus élémentaire qui
     * soit (stack traces, chemins de fichiers, requêtes SQL) rendue publique.
     * `docker-compose.prod.yml` surcharge déjà `APP_DEBUG=false`, mais rien ne
     * garantissait jusqu'ici qu'une régression de configuration (orchestrateur
     * mal renseigné, retour au défaut `.env` `APP_DEBUG=true`) soit interceptée
     * au boot plutôt que silencieusement servie.
     */
    private static function assertNotDebugInProduction(string $env, bool $debug): void
    {
        if ($debug && SecretFactory::isProduction($env)) {
            throw new RuntimeException(
                'APP_DEBUG ne peut être actif qu\'avec APP_ENV=dev ou test : les traces '
                . 'd\'erreur détaillées exposeraient des informations internes en '
                . 'production. Positionnez APP_DEBUG=false (ou 0) pour cet environnement.',
            );
        }
    }

    /**
     * Câble le côté entrant du Pont d'Authentification Universel (RFC-021).
     *
     * - Secret partagé fail-closed : résolu par SecretFactory::auth() avant l'appel
     *   (absent ou < 32 octets ⇒ avortement du boot en production).
     * - `SecurityContext` : porteur d'identité à portée requête — SEUL service
     *   mutable du pont. ResettableInterface ⇒ vidé à chaque boucle worker par
     *   AbstractKernel::reset() → Container::reset().
     * - Schémas entrants, par ordre de priorité : assertion de passerelle puis
     *   Bearer JWT (HS256, allow-list stricte, iss/aud épinglés). Ajoutez ici
     *   ApiKeyAuthenticator / BasicAuthenticator selon vos besoins.
     *
     * La propagation sortante est construite à part, par buildAuthenticatedClient().
     *
     * @return array{AuthenticationBridgeInterface, list<AuthenticatorInterface>} Le pont et ses
     *         schémas, à qui le limiteur pré-authentification demande si une requête porte un identifiant.
     */
    private static function wireUniversalAuthBridge(
        Container $container,
        Config $config,
        AuthKeys $authKeys,
        CacheInterface $cache,
        string $env,
    ): array {
        $securityContext = new SecurityContext();
        $container->set(SecurityContextInterface::class, $securityContext);

        // Vérificateur des assertions entrantes (HMAC-SHA256, X-Wfl-Assert-User).
        $assertionVerifier = new AuthBridgeVerifier($authKeys->assertion);

        $jwtValidator = new JwtValidator(
            config: new JwtConfig(
                algorithms: ['HS256'],
                issuer: $config->getString('waffle.auth.jwt.issuer') ?? 'https://waffle-dev.local',
                audience: $config->getString('waffle.auth.jwt.audience') ?? 'waffle-skeleton',
            ),
            keys: new StaticKeyResolver(['HS256' => $authKeys->jwt]),
        );

        // AXE6 / AUTH-01 : WebAuthn (passkeys), câblé par WebAuthnFactory : vérification
        // de l'utilisateur `required` par défaut, défis à usage unique et passkeys dans
        // le stockage partagé (Redis avec le cache Redis). Hors dev et test, un cache
        // sans comparaison atomique refuse le démarrage (S-WA-03). Avec
        // `waffle.auth.webauthn.enabled: false`, rien n'est câblé : aucun authenticator.
        $webAuthn = WebAuthnFactory::authenticators($container, $config, $cache, self::securityLogger(), $env);

        $authenticators = [
            new AssertionAuthenticator($assertionVerifier),
            new JwtAuthenticator($jwtValidator),
            ...$webAuthn,
        ];
        $authBridge = new AuthenticationBridge($securityContext, $authenticators);
        $container->set(AuthenticationBridgeInterface::class, $authBridge);

        return [$authBridge, $authenticators];
    }

    /**
     * Propagation sortante du pont (RFC-021 §4.7) : le client PSR-18 est décoré —
     * toute requête vers un hôte de `waffle.auth.assert_hosts` porte automatiquement
     * l'assertion signée quand une identité est active. La variante « settling »
     * garde un lot concurrent sous les décorateurs de résilience (RFC-024 §3.3) :
     * chaque requête du lot reçoit ses identifiants, le lot part d'un bloc.
     */
    private static function buildAuthenticatedClient(
        Config $config,
        SecurityContextInterface $securityContext,
        AuthKeys $authKeys,
        Client $httpClient,
    ): AuthenticatedSettlingClient {
        $assertHosts = ConfigList::strings($config, 'waffle.auth.assert_hosts');

        return new AuthenticatedSettlingClient($httpClient, [
            new AssertionCredentialsProvider(
                signer: new AuthBridgeSigner($authKeys->assertion),
                context: $securityContext,
                allowedHosts: $assertHosts,
                tenant: $config->getString('waffle.auth.tenant'),
            ),
        ]);
    }

    /**
     * Construit l'adaptateur de cache PSR-16 choisi par `waffle.cache.adapter`.
     *
     * Retombe sur le ArrayCache en mémoire si aucun adaptateur n'est configuré.
     */
    public static function buildCache(
        string $root,
        Config $config,
        ?ConnectionTrackerInterface $tracker = null,
    ): CacheInterface {
        $adapter = $config->getString('waffle.cache.adapter') ?? CacheConstant::BACKEND_ARRAY;
        $directory = $config->getString('waffle.cache.directory') ?? 'var/cache/psr16';
        $options = [
            'directory' => $root . DIRECTORY_SEPARATOR . $directory,
            'dsn' => $config->getString('waffle.cache.redis_dsn'),
            'default_ttl' => $config->getInt('waffle.cache.default_ttl'),
            'prefix' => $config->getString('waffle.cache.prefix'),
        ];

        return new CacheFactory($tracker)->create($adapter, $options);
    }

    /**
     * Le cache PSR-16 des passkeys, quand leur magasin n'est pas Redis. Une cérémonie
     * tient sur deux requêtes, et l'adaptateur `array` est vidé à la fin de chacune : en
     * dev et en test, un cache `file` à part le remplace. Ailleurs, le cache est rendu tel
     * quel, et WebAuthnFactory refuse le démarrage sans Redis (S-WA-03).
     */
    private static function passkeyCache(
        string $root,
        Config $config,
        CacheInterface $cache,
        string $env,
    ): CacheInterface {
        $adapter = $config->getString('waffle.cache.adapter') ?? CacheConstant::BACKEND_ARRAY;
        if (
            $adapter !== CacheConstant::BACKEND_ARRAY
            || !WebAuthnFactory::enabled($config)
            || SecretFactory::isProduction($env)
        ) {
            return $cache;
        }

        return new CacheFactory()->create(CacheConstant::BACKEND_FILE, [
            'directory' => $root . DIRECTORY_SEPARATOR . self::PASSKEY_DIRECTORY,
        ]);
    }

    /**
     * Construit le pool de connexions PDO (RFC-022) — délégué à la fabrique
     * dédiée {@see ConnectionPoolFactory} (DSN par moteur, taille pilotée par
     * DB_POOL_SIZE) ; conservé ici pour l'API publique historique (bin/waffle).
     */
    public static function buildConnectionPool(
        Config $config,
        ?ConnectionTrackerInterface $tracker = null,
    ): PDOConnectionPool {
        return ConnectionPoolFactory::create($config, $tracker);
    }
}
