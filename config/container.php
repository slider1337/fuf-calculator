<?php

declare(strict_types=1);

use App\Application\ActualExpenseService;
use App\Application\AuthService;
use App\Application\Port\ActualExpenseRepositoryInterface;
use App\Application\Port\AuthTokenRepositoryInterface;
use App\Application\Port\MailerInterface;
use App\Application\Port\RegistrationRepositoryInterface;
use App\Application\Port\SettingsRepositoryInterface;
use App\Application\Port\TripRepositoryInterface;
use App\Application\Port\UserRepositoryInterface;
use App\Application\RegistrationService;
use App\Application\SettingsService;
use App\Application\TripListService;
use App\Application\TripService;
use App\Application\UserService;
use App\Domain\Service\PriceCalculatorService;
use App\Domain\Service\RegistrationBillingService;
use App\Infrastructure\Http\Auth\AuthMiddleware;
use App\Infrastructure\Http\Controller\ActualExpenseController;
use App\Infrastructure\Http\Controller\AuthController;
use App\Infrastructure\Http\Controller\RegistrationController;
use App\Infrastructure\Http\Controller\SettingsController;
use App\Infrastructure\Http\Controller\TripController;
use App\Infrastructure\Http\Controller\UserController;
use App\Infrastructure\Mail\SymfonyMailer;
use App\Infrastructure\Persistence\SqliteActualExpenseRepository;
use App\Infrastructure\Persistence\SqliteAuthTokenRepository;
use App\Infrastructure\Persistence\SqliteConnection;
use App\Infrastructure\Persistence\SqliteRegistrationRepository;
use App\Infrastructure\Persistence\SqliteSettingsRepository;
use App\Infrastructure\Persistence\SqliteTripRepository;
use App\Infrastructure\Persistence\SqliteUserRepository;
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use function DI\autowire;
use function DI\factory;

return static function (): ContainerInterface {
    $builder = new ContainerBuilder();

    $builder->addDefinitions([
        App\Application\Port\TermUpdateRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteTermUpdateRepository::class),
        App\Application\Port\RegistrationModeRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteRegistrationModeRepository::class),
        App\Application\Port\MemberBookingRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteMemberBookingRepository::class),
        App\Application\Port\ParticipationRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteParticipationRepository::class),
        App\Application\Port\TermRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteTermRepository::class),
        App\Application\Port\BookingPolicy::class => factory(static fn(ContainerInterface $c) => \App\Infrastructure\ContainerServices::get($c,App\Application\AccessPolicy::class)),
        App\Application\Port\MemberDirectoryPort::class => autowire(App\Infrastructure\EasyVereinMemberDirectory::class),
        App\Application\ScheduledReconciliation::class => autowire()->constructorParameter('external', factory(static fn(ContainerInterface $c) => new App\Infrastructure\EasyVereinParticipationAdapter(\App\Infrastructure\ContainerServices::get($c,App\Infrastructure\ReconciliationReadClient::class),false))),
        App\Application\TermUpdateService::class => autowire()->constructorParameter('displayClient', DI\get(App\Infrastructure\LocalTermCatalog::class)),
        App\Application\BookingService::class => autowire()->constructorParameter('participations', DI\get(App\Application\Port\ParticipationRepositoryInterface::class)),
        App\Application\MemberBookingService::class => autowire()->constructorParameter('displayDirectory', factory(static fn(ContainerInterface $c) => new App\Infrastructure\EasyVereinMemberDirectory(\App\Infrastructure\ContainerServices::get($c,App\Infrastructure\LocalTermCatalog::class)))),
        App\Application\TermCatalogService::class => autowire()->constructorParameter('client', DI\get(App\Infrastructure\LocalTermCatalog::class)),
        App\Infrastructure\EasyVereinTokenStore::class => factory(static fn() => App\Infrastructure\EasyVereinTokenStore::fromEnvironment()),
        App\Infrastructure\EasyVereinApi::class => autowire()->constructorParameter('enabled', getenv('FUF_BOOKING_OWNER') !== 'wordpress'),
        App\Application\Port\EasyVereinReadClient::class => autowire(App\Infrastructure\EasyVereinReadHttpClient::class),
        App\Application\Port\EasyVereinWriteClient::class => factory(static fn(ContainerInterface $c) => new App\Infrastructure\EasyVereinWriteHttpClient(\App\Infrastructure\ContainerServices::get($c,App\Application\Port\EasyVereinReadClient::class),\App\Infrastructure\ContainerServices::get($c,App\Infrastructure\EasyVereinApi::class),getenv('EASYVEREIN_WRITE_MODE') ?: 'off',\App\Infrastructure\ContainerServices::get($c,App\Infrastructure\ParticipationFeed::class))),
        App\Infrastructure\TripInvoiceExport::class => autowire()->constructorParameter('api', factory(static function (ContainerInterface $c): App\Infrastructure\EasyVereinApi {
            return new App\Infrastructure\EasyVereinApi(
                App\Infrastructure\ContainerServices::get($c, App\Infrastructure\EasyVereinTokenStore::class),
                App\Infrastructure\ContainerServices::get($c, App\Infrastructure\ProviderRequestBudget::class)
            );
        })),
        App\Infrastructure\Http\Controller\ParticipationController::class => autowire()->constructorParameter('importReader', factory(static function (ContainerInterface $c): App\Infrastructure\EasyVereinParticipationAdapter {
            $api = new App\Infrastructure\EasyVereinApi(
                App\Infrastructure\ContainerServices::get($c, App\Infrastructure\EasyVereinTokenStore::class),
                App\Infrastructure\ContainerServices::get($c, App\Infrastructure\ProviderRequestBudget::class)
            );
            $reads = new App\Infrastructure\EasyVereinReadHttpClient($api);
            return new App\Infrastructure\EasyVereinParticipationAdapter(new App\Infrastructure\EasyVereinWriteHttpClient($reads, $api, 'off'), false);
        })),
        App\Application\Port\ParticipationPort::class => autowire(App\Infrastructure\EasyVereinParticipationAdapter::class),
        App\Application\Port\AccessRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteAccessRepository::class),
        App\Application\Port\ActorInterface::class => autowire(App\Infrastructure\Http\Auth\SessionActor::class),
        App\Application\Port\EventRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteEventRepository::class),
        App\Application\Port\FormRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteFormRepository::class),
        App\Application\Port\BookingRepositoryInterface::class => autowire(App\Infrastructure\Persistence\SqliteBookingRepository::class),
        App\Application\Port\ExternalEventPort::class => autowire(App\Infrastructure\EasyVereinEventAdapter::class),
        App\Application\Port\ExternalTermUpdatePort::class => autowire(App\Infrastructure\EasyVereinEventAdapter::class),
        PDO::class => static function (): PDO {
            $dbPath = getenv('DB_PATH') ?: (__DIR__ . '/../database/fuf.sqlite');
            return SqliteConnection::create($dbPath);
        },
        SettingsRepositoryInterface::class => autowire(SqliteSettingsRepository::class),
        TripRepositoryInterface::class => autowire(SqliteTripRepository::class),
        RegistrationRepositoryInterface::class => autowire(SqliteRegistrationRepository::class),
        ActualExpenseRepositoryInterface::class => autowire(SqliteActualExpenseRepository::class),
        UserRepositoryInterface::class => autowire(SqliteUserRepository::class),
        AuthTokenRepositoryInterface::class => autowire(SqliteAuthTokenRepository::class),
        MailerInterface::class => factory(static function (): MailerInterface {
            $dsn = getenv('MAILER_DSN') ?: 'null://null';
            $from = getenv('MAIL_FROM') ?: 'noreply@example.com';
            $mailer = new SymfonyMailer($dsn, $from);
            return getenv('MAIL_DELIVERY_MODE') === 'production' ? $mailer : new App\Infrastructure\Mail\TestRecipientMailer($mailer);
        }),
        App\Infrastructure\Http\Auth\EasyVereinProvider::class => factory(static function (): App\Infrastructure\Http\Auth\EasyVereinProvider {
            return new App\Infrastructure\Http\Auth\EasyVereinProvider(
                getenv('EASYVEREIN_CLIENT_ID') ?: '',
                getenv('EASYVEREIN_CLIENT_SECRET') ?: '',
                getenv('APP_URL') ?: '',
            );
        }),
        AuthService::class => factory(static function (ContainerInterface $c): AuthService {
            $appUrl = getenv('APP_URL') ?: 'http://localhost:8080';
            return new AuthService(
                \App\Infrastructure\ContainerServices::get($c,UserRepositoryInterface::class),
                \App\Infrastructure\ContainerServices::get($c,AuthTokenRepositoryInterface::class),
                \App\Infrastructure\ContainerServices::get($c,MailerInterface::class),
                $appUrl,
            );
        }),
        SettingsService::class => autowire(),
        TripService::class => autowire(),
        TripListService::class => autowire(),
        RegistrationService::class => autowire(),
        ActualExpenseService::class => autowire(),
        UserService::class => autowire(),
        PriceCalculatorService::class => autowire(),
        RegistrationBillingService::class => autowire(),
        SettingsController::class => autowire(),
        TripController::class => autowire(),
        RegistrationController::class => autowire(),
        ActualExpenseController::class => autowire(),
        AuthController::class => autowire(),
        UserController::class => autowire(),
        AuthMiddleware::class => autowire(),
    ]);

    return $builder->build();
};
