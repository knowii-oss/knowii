<?php

namespace App\Providers;

use App\Actions\AccessGroups\AddAccessGroupMember;
use App\Actions\AccessGroups\ChangeAccessEnd;
use App\Actions\AccessGroups\CreateAccessGroup;
use App\Actions\AccessGroups\DeleteAccessGroup;
use App\Actions\AccessGroups\EndAccessReason;
use App\Actions\AccessGroups\RemoveAccessGroupMember;
use App\Actions\AccessGroups\SetAccessGroupRules;
use App\Actions\AccessGroups\SetAccessGroupSpaceGroups;
use App\Actions\AccessGroups\UpdateAccessGroup;
use App\Actions\Auth\ConfirmAccountDeletion;
use App\Actions\Auth\EndOtherSessions;
use App\Actions\Auth\EntitlementsClient;
use App\Actions\Auth\LinkIdentity;
use App\Actions\Auth\MagicLinks;
use App\Actions\Auth\OpenIdConnectClient;
use App\Actions\Auth\SignInWithOpenIdConnect;
use App\Actions\Auth\TakeOverUnverifiedAccount;
use App\Actions\Auth\UnlinkIdentity;
use App\Actions\Chat\CreateChatMessage;
use App\Actions\Chat\DeleteChatMessage;
use App\Actions\Chat\MarkChatAsRead;
use App\Actions\Chat\UpdateChatMessage;
use App\Actions\Cohorts\CloseCohort;
use App\Actions\Cohorts\CreateCohort;
use App\Actions\Cohorts\DeleteCohort;
use App\Actions\Cohorts\EnterCohort;
use App\Actions\Cohorts\KeepCohortPlaces;
use App\Actions\Cohorts\OpenCohort;
use App\Actions\Cohorts\OpenCohortSpaces;
use App\Actions\Cohorts\SetCohortHosts;
use App\Actions\Cohorts\UpdateCohort;
use App\Actions\Comments\CreateComment;
use App\Actions\Comments\DeleteComment;
use App\Actions\Comments\SettleLessonQuestion;
use App\Actions\Comments\UpdateComment;
use App\Actions\Communities\CreateCommunity;
use App\Actions\Communities\DeleteCommunity;
use App\Actions\Communities\ExportCommunity;
use App\Actions\Communities\PauseJoins;
use App\Actions\Communities\TransferCommunityOwnership;
use App\Actions\Communities\UpdateCommunity;
use App\Actions\Communities\UpdateCommunityIndexing;
use App\Actions\Communities\UpdateCommunityJoinPolicy;
use App\Actions\Communities\UpdateGettingStarted;
use App\Actions\Communities\UpdateModeratorPermissions;
use App\Actions\Communities\UpdateOnboarding;
use App\Actions\Communities\VerifyCommunityNameAvailability;
use App\Actions\CommunityMembers\AcceptCommunityInvitation;
use App\Actions\CommunityMembers\CancelCommunityInvitation;
use App\Actions\CommunityMembers\InviteCommunityMember;
use App\Actions\CommunityMembers\JoinCommunity;
use App\Actions\CommunityMembers\LeaveCommunity;
use App\Actions\CommunityMembers\LiftCommunityJoinBlock;
use App\Actions\CommunityMembers\RemoveCommunityMember;
use App\Actions\CommunityMembers\UpdateCommunityMemberRole;
use App\Actions\Content\LeaveMarkers;
use App\Actions\Content\RenderContentAgain;
use App\Actions\Conversations\LeaveConversation;
use App\Actions\Conversations\MarkConversationAsRead;
use App\Actions\Conversations\SendDirectMessage;
use App\Actions\Conversations\StartConversation;
use App\Actions\CourseMaterials\CreateCourseMaterial;
use App\Actions\CourseMaterials\DeleteCourseMaterial;
use App\Actions\CourseMaterials\ReorderCourseMaterials;
use App\Actions\CourseMaterials\UpdateCourseMaterial;
use App\Actions\DeleteUser;
use App\Actions\EmailOctopus\PruneEmailOctopusContacts;
use App\Actions\Entitlements\ReceiveEntitlementEvent;
use App\Actions\Entitlements\RefreshEntitlements;
use App\Actions\Entitlements\SyncEntitlementRules;
use App\Actions\Events\AnswerEvent;
use App\Actions\Events\AskAboutReplay;
use App\Actions\Events\CreateEvent;
use App\Actions\Events\DeleteEvent;
use App\Actions\Events\DuplicateEvent;
use App\Actions\Events\MakeNextReplay;
use App\Actions\Events\RemindEvents;
use App\Actions\Events\RemoveReplay;
use App\Actions\Events\SaveReplay;
use App\Actions\Events\SetEventState;
use App\Actions\Events\TakePeopleOut;
use App\Actions\Events\UpdateEvent;
use App\Actions\Files\ChangeFileAddresses;
use App\Actions\Files\CheckPlace;
use App\Actions\Files\ListPlaces;
use App\Actions\Files\SettleFiles;
use App\Actions\Films\FinishFilms;
use App\Actions\InvitationImports\ConfirmInvitationImport;
use App\Actions\InvitationImports\CreateInvitationImport;
use App\Actions\InvitationImports\DeleteInvitationImport;
use App\Actions\InvitationImports\ImportAudience;
use App\Actions\InvitationImports\ResendInvitationImport;
use App\Actions\InvitationImports\SendInvitationImportMails;
use App\Actions\InviteLinks\CreateInviteLink;
use App\Actions\InviteLinks\DeleteInviteLink;
use App\Actions\InviteLinks\JoinCommunityThroughInviteLink;
use App\Actions\InviteLinks\UpdateInviteLink;
use App\Actions\Mail\CheckMailBudget;
use App\Actions\Mail\LiftEmailSuppression;
use App\Actions\Mail\ReceiveMailWebhook;
use App\Actions\Mail\RecordSentEmails;
use App\Actions\Mail\RemoveResendSuppression;
use App\Actions\Mail\ResendMailUsage;
use App\Actions\MemberTags\AddMemberTagMember;
use App\Actions\MemberTags\CreateMemberTag;
use App\Actions\MemberTags\DeleteMemberTag;
use App\Actions\MemberTags\RemoveMemberTagMember;
use App\Actions\MemberTags\UpdateMemberTag;
use App\Actions\Newsletter\SubscribeToNewsletter;
use App\Actions\Notifications\BuildCatchUp;
use App\Actions\Notifications\ChooseSpaceLevels;
use App\Actions\Notifications\FollowThreads;
use App\Actions\Notifications\ListNotifications;
use App\Actions\Notifications\MarkNotificationsRead;
use App\Actions\Notifications\MarkNotificationsSeen;
use App\Actions\Notifications\Notify;
use App\Actions\Notifications\PauseNotificationEmail;
use App\Actions\Notifications\PlanNotificationMail;
use App\Actions\Notifications\PruneNotifications;
use App\Actions\Notifications\StopCommunityEmail;
use App\Actions\Notifications\StopEmailGroup;
use App\Actions\Notifications\TrackSpaceVisits;
use App\Actions\Notifications\UpdateNotificationEmailSettings;
use App\Actions\Pages\CreatePage;
use App\Actions\Pages\DeletePage;
use App\Actions\Pages\ReorderPages;
use App\Actions\Pages\SetCommentsClosed;
use App\Actions\Pages\SetFreePreview;
use App\Actions\Pages\TrackLessonProgress;
use App\Actions\Pages\UpdatePage;
use App\Actions\Plans\EndCommunityPlan;
use App\Actions\Plans\GiveCommunityPlan;
use App\Actions\Posts\CreatePost;
use App\Actions\Posts\DeletePost;
use App\Actions\Posts\PinPost;
use App\Actions\Posts\UpdatePost;
use App\Actions\Programs\ArchiveProgram;
use App\Actions\Programs\CreateProgram;
use App\Actions\Programs\CreateProgramFromCourse;
use App\Actions\Programs\DeleteProgram;
use App\Actions\Programs\FollowProgram;
use App\Actions\Programs\MarkProgramSteps;
use App\Actions\Programs\MarkStageResult;
use App\Actions\Programs\PublishProgram;
use App\Actions\Programs\ReorderPrograms;
use App\Actions\Programs\SaveProgramPath;
use App\Actions\Programs\UnpublishProgram;
use App\Actions\Programs\UpdateProgram;
use App\Actions\Quizzes\AttemptQuiz;
use App\Actions\Quizzes\DeleteQuiz;
use App\Actions\Quizzes\SaveQuiz;
use App\Actions\Reactions\ToggleReaction;
use App\Actions\Reports\CloseModerationCases;
use App\Actions\Reports\DecideModerationCase;
use App\Actions\Reports\ReportContent;
use App\Actions\Reports\WithdrawReport;
use App\Actions\Resources\CaptureResourcePage;
use App\Actions\Resources\CreateCommunityResource;
use App\Actions\Resources\DeleteCommunityResource;
use App\Actions\Resources\UpdateCommunityResource;
use App\Actions\Retention\PruneExpiredData;
use App\Actions\Rooms\JoinRoom;
use App\Actions\Rooms\ModerateRoom;
use App\Actions\Rooms\RecordRoom;
use App\Actions\Rooms\RunRoom;
use App\Actions\Search\BuildSearch;
use App\Actions\Search\SearchCommunity;
use App\Actions\Search\SearchTexts;
use App\Actions\SpaceGroups\CreateSpaceGroup;
use App\Actions\SpaceGroups\DeleteSpaceGroup;
use App\Actions\SpaceGroups\ReorderSpaceGroups;
use App\Actions\SpaceGroups\SetSpaceGroupAccessGroups;
use App\Actions\SpaceGroups\UpdateSpaceGroup;
use App\Actions\Spaces\CreateSpace;
use App\Actions\Spaces\DeleteSpace;
use App\Actions\Spaces\ReorderSpaces;
use App\Actions\Spaces\UpdateSpace;
use App\Actions\Spaces\UpdateSpaceLockScreen;
use App\Actions\Uploads\BuildUploadSizes;
use App\Actions\Uploads\CompareStorage;
use App\Actions\Uploads\MeasureUploads;
use App\Actions\Uploads\UploadImage;
use App\Actions\Users\BlockMember;
use App\Actions\Users\ChangeEmailAddress;
use App\Actions\Users\DeleteMemberContent;
use App\Actions\Users\ExportUser;
use App\Actions\Users\RecordLastVisit;
use App\Actions\Users\UpdateAvatar;
use App\Actions\Users\UpdateMemberListVisibility;
use App\Actions\Users\UpdateNotificationSettings;
use App\Actions\Users\UpdateOnlineStatus;
use App\Actions\Users\UpdateTimeZone;
use App\Actions\Users\VerifyUsernameAvailability;
use App\ApiRoutes;
use App\Broadcasting\AccountBoundBroadcaster;
use App\Constants;
use App\Contracts\AccessGroups\AddsAccessGroupMembers;
use App\Contracts\AccessGroups\ChangesAccessEnds;
use App\Contracts\AccessGroups\CreatesAccessGroups;
use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Contracts\AccessGroups\EndsAccessReasons;
use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Contracts\AccessGroups\SetsAccessGroupRules;
use App\Contracts\AccessGroups\SetsAccessGroupSpaceGroups;
use App\Contracts\AccessGroups\UpdatesAccessGroups;
use App\Contracts\Auth\ConfirmsAccountDeletions;
use App\Contracts\Auth\ConsumesMagicLinks;
use App\Contracts\Auth\EndsOtherSessions;
use App\Contracts\Auth\LinksIdentities;
use App\Contracts\Auth\ReadsOpenIdConnectIdentities;
use App\Contracts\Auth\ReadsSubjectEntitlements;
use App\Contracts\Auth\SendsMagicLinks;
use App\Contracts\Auth\SignsInWithOpenIdConnect;
use App\Contracts\Auth\TakesOverUnverifiedAccounts;
use App\Contracts\Auth\UnlinksIdentities;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Chat\MarksChatAsRead;
use App\Contracts\Chat\UpdatesChatMessages;
use App\Contracts\Cohorts\ClosesCohorts;
use App\Contracts\Cohorts\CreatesCohorts;
use App\Contracts\Cohorts\DeletesCohorts;
use App\Contracts\Cohorts\EntersCohorts;
use App\Contracts\Cohorts\KeepsCohortPlaces;
use App\Contracts\Cohorts\OpensCohorts;
use App\Contracts\Cohorts\OpensCohortSpaces;
use App\Contracts\Cohorts\SetsCohortHosts;
use App\Contracts\Cohorts\UpdatesCohorts;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\SettlesLessonQuestions;
use App\Contracts\Comments\UpdatesComments;
use App\Contracts\Communities\CreatesCommunities;
use App\Contracts\Communities\DeletesCommunities;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Communities\PausesJoins;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesCommunityIndexing;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Contracts\Communities\UpdatesGettingStarted;
use App\Contracts\Communities\UpdatesModeratorPermissions;
use App\Contracts\Communities\UpdatesOnboarding;
use App\Contracts\Communities\VerifiesCommunityNameAvailability;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\CancelsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\LiftsCommunityJoinBlocks;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Content\LeavesMarkers;
use App\Contracts\Content\RendersContentAgain;
use App\Contracts\Conversations\LeavesConversations;
use App\Contracts\Conversations\MarksConversationsAsRead;
use App\Contracts\Conversations\SendsDirectMessages;
use App\Contracts\Conversations\StartsConversations;
use App\Contracts\CourseMaterials\CreatesCourseMaterials;
use App\Contracts\CourseMaterials\DeletesCourseMaterials;
use App\Contracts\CourseMaterials\ReordersCourseMaterials;
use App\Contracts\CourseMaterials\UpdatesCourseMaterials;
use App\Contracts\Entitlements\ReceivesEntitlementEvents;
use App\Contracts\Entitlements\RefreshesEntitlements;
use App\Contracts\Entitlements\SyncsEntitlementRules;
use App\Contracts\Events\AnswersEvents;
use App\Contracts\Events\AsksAboutReplays;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\MakesNextReplays;
use App\Contracts\Events\RemindsEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Files\ChangesFileAddresses;
use App\Contracts\Files\ChecksPlaces;
use App\Contracts\Files\ListsPlaces;
use App\Contracts\Files\SettlesFiles;
use App\Contracts\Films\FilmMaker;
use App\Contracts\Films\FinishesFilms;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InvitationImports\DeletesInvitationImports;
use App\Contracts\InvitationImports\ImportsAudiences;
use App\Contracts\InvitationImports\ResendsInvitationImports;
use App\Contracts\InvitationImports\SendsInvitationImportMails;
use App\Contracts\InviteLinks\CreatesInviteLinks;
use App\Contracts\InviteLinks\DeletesInviteLinks;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\InviteLinks\UpdatesInviteLinks;
use App\Contracts\Mail\ChecksMailBudgets;
use App\Contracts\Mail\LiftsEmailSuppressions;
use App\Contracts\Mail\ReadsMailUsage;
use App\Contracts\Mail\ReceivesMailWebhooks;
use App\Contracts\Mail\RecordsSentEmails;
use App\Contracts\Mail\RemovesProviderSuppressions;
use App\Contracts\MemberTags\AddsMemberTagMembers;
use App\Contracts\MemberTags\CreatesMemberTags;
use App\Contracts\MemberTags\DeletesMemberTags;
use App\Contracts\MemberTags\RemovesMemberTagMembers;
use App\Contracts\MemberTags\UpdatesMemberTags;
use App\Contracts\Newsletter\SubscribesToNewsletter;
use App\Contracts\Notifications\BuildsCatchUp;
use App\Contracts\Notifications\ChoosesSpaceLevels;
use App\Contracts\Notifications\FollowsThreads;
use App\Contracts\Notifications\ListsNotifications;
use App\Contracts\Notifications\MarksNotificationsRead;
use App\Contracts\Notifications\MarksNotificationsSeen;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PausesNotificationEmail;
use App\Contracts\Notifications\PlansNotificationMail;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Notifications\StopsCommunityEmail;
use App\Contracts\Notifications\StopsEmailGroups;
use App\Contracts\Notifications\TracksSpaceVisits;
use App\Contracts\Notifications\UpdatesNotificationEmailSettings;
use App\Contracts\Pages\CreatesPages;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Pages\ReordersPages;
use App\Contracts\Pages\SetsCommentsClosed;
use App\Contracts\Pages\SetsFreePreviews;
use App\Contracts\Pages\TracksLessonProgress;
use App\Contracts\Pages\UpdatesPages;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Posts\PinsPosts;
use App\Contracts\Posts\UpdatesPosts;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\CreatesProgramsFromCourses;
use App\Contracts\Programs\DeletesPrograms;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Contracts\Programs\MarksStageResults;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\ReordersPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Contracts\Programs\UpdatesPrograms;
use App\Contracts\Quizzes\AttemptsQuizzes;
use App\Contracts\Quizzes\DeletesQuizzes;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\Reactions\TogglesReactions;
use App\Contracts\Realtime\EndsLiveConnections;
use App\Contracts\Realtime\ReadsPresenceChannels;
use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Reports\DecidesModerationCases;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Resources\CapturesResourcePages;
use App\Contracts\Resources\CreatesCommunityResources;
use App\Contracts\Resources\DeletesCommunityResources;
use App\Contracts\Resources\UpdatesCommunityResources;
use App\Contracts\Retention\PrunesExpiredData;
use App\Contracts\Retention\PrunesMailingListContacts;
use App\Contracts\Rooms\JoinsRooms;
use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\ModeratesRooms;
use App\Contracts\Rooms\Recorder;
use App\Contracts\Rooms\RecordsRooms;
use App\Contracts\Rooms\RunsRooms;
use App\Contracts\Search\BuildsSearch;
use App\Contracts\Search\SearchesCommunity;
use App\Contracts\Search\SearchesTexts;
use App\Contracts\SpaceGroups\CreatesSpaceGroups;
use App\Contracts\SpaceGroups\DeletesSpaceGroups;
use App\Contracts\SpaceGroups\ReordersSpaceGroups;
use App\Contracts\SpaceGroups\SetsSpaceGroupAccessGroups;
use App\Contracts\SpaceGroups\UpdatesSpaceGroups;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\DeletesSpaces;
use App\Contracts\Spaces\ReordersSpaces;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Contracts\Uploads\BuildsUploadSizes;
use App\Contracts\Uploads\ComparesStorage;
use App\Contracts\Uploads\MeasuresUploads;
use App\Contracts\Uploads\UploadsImages;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\ChangesEmailAddresses;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\DeletesMemberContent;
use App\Contracts\Users\ExportsUsers;
use App\Contracts\Users\RecordsLastVisits;
use App\Contracts\Users\UpdatesAvatars;
use App\Contracts\Users\UpdatesMemberListVisibility;
use App\Contracts\Users\UpdatesNotificationSettings;
use App\Contracts\Users\UpdatesOnlineStatus;
use App\Contracts\Users\UpdatesTimeZones;
use App\Contracts\Users\VerifiesUsernameAvailability;
use App\Http\Controllers\API\EventApiController;
use App\Http\Controllers\API\ReportApiController;
use App\Http\Controllers\Inertia\MemberController;
use App\Http\Middleware\EnsureRequestIsJson;
use App\Http\Middleware\StartSessionWithoutTokenAddresses;
use App\Models\User;
use App\Support\CohortAccess;
use App\Support\EmailChangeBudget;
use App\Support\Films\HttpFilmMaker;
use App\Support\LeakedPasswordCheck;
use App\Support\MailSettings;
use App\Support\MemberTagsOfMembers;
use App\Support\PreviewAccess;
use App\Support\PrivatePostgresConnection;
use App\Support\ProgramAccess;
use App\Support\ProviderRemovals;
use App\Support\RequestCredential;
use App\Support\ResendClient;
use App\Support\ReverbLiveConnections;
use App\Support\ReverbPresenceChannels;
use App\Support\Rooms\HttpRecorder;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Sessions\SharedSessions;
use App\Support\SpaceAccess;
use App\Support\TextKey;
use Barryvdh\LaravelIdeHelper\IdeHelperServiceProvider;
use Closure;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Markdown as MailMarkdown;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use LogicException;
use PDO;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The key of a text that a request sends (#1981): a controller that saves a new text takes it as a parameter
        $this->app->bind(TextKey::class, static fn (Application $app): TextKey => TextKey::of($app->make(Request::class)));

        if ($this->app->isLocal()) {
            $this->app->register(IdeHelperServiceProvider::class);
        }

        // An error of a query on the progress of a person has no values (#1864)
        Connection::resolverFor('pgsql', static fn (PDO|Closure $pdo, string $database, string $prefix, array $config): Connection => new PrivatePostgresConnection($pdo, $database, $prefix, $config));

        // A request writes in the session only what it changed
        $this->app->singleton('session', static fn (Application $app): SessionManager => new SharedSessions($app));

        // The session middleware keeps no address that holds a link token or a signature as the previous address (ADR 0062,
        // ADR 0064). Bound in place of the middleware of the framework, built as the framework builds it (one instance, with
        // the cache that blocks a session), so that the web group and the first-party requests of the API use it, and the
        // middleware keeps its name and its place in the order of the middleware
        $this->app->singleton(StartSession::class, static fn (Application $app): StartSession => new StartSessionWithoutTokenAddresses(
            $app->make(SessionManager::class),
            static fn (): CacheFactory => $app->make(CacheFactory::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The reverse proxy in front (SELF_HOSTING.md): without a trusted proxy, Laravel sees the proxy address and the http scheme
        $trustedProxies = config()->string('app.trusted_proxies');
        if (trim($trustedProxies) !== '') {
            TrustProxies::at(trim($trustedProxies) === '*' ? '*' : array_map('trim', explode(',', $trustedProxies)));
        }

        // From a trusted proxy, the application reads the address of the client, the host name, the port and the scheme, and
        // no other value. The list holds for every way to trust a proxy, so it is set also when TRUSTED_PROXIES is empty
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        // Every "{{ }}" of a Markdown mail prints its value as text, not as a link or as HTML (ADR 0069). A sentence with a
        // value of a person goes through App\Support\MailText::plain(), which also makes it one line with no Markdown at all
        MailMarkdown::withSecuredEncoding();

        // The transport of the mail provider, with the idempotency key of a notification mail and with timeouts (ADR 0084)
        $this->callAfterResolving('mail.manager', static function (MailManager $manager): void {
            $manager->extend('resend', static fn (): ResendTransport => new ResendTransport(ResendClient::withKey(
                MailSettings::resendKey() ?? throw new LogicException('The mailer resend needs RESEND_KEY'),
            )));
        });

        // A new password (the sign-up link page, the change, the reset) has at least 12 characters, and is not a known leaked
        // password when the instance setting is on (ADR 0078). A password of before that is shorter still signs in
        Password::defaults(static function (): Password {
            $rule = Password::min(Constants::MIN_LENGTH_USER_PASSWORD);

            return config()->boolean('auth.password_refuse_leaked') ? $rule->uncompromised() : $rule;
        });

        // The check of the leaked passwords waits a short time for the service, and logs when it gets no answer (ADR 0078)
        // The validation provider of the framework is deferred: an extender replaces its verifier when it is first made
        app()->extend(UncompromisedVerifier::class, static fn (object $verifier, Application $app): LeakedPasswordCheck => new LeakedPasswordCheck(
            $app->make(HttpFactory::class),
            config()->integer('auth.password_leaked_timeout'),
        ));

        // The media server of the live rooms (#1930, ADR 0092). Only an instance with its settings asks for it
        app()->singleton(MediaServer::class, static fn (Application $app): LiveKitMediaServer => new LiveKitMediaServer(
            $app->make(HttpFactory::class),
            config()->string('rooms.api_url'),
            config()->string('rooms.api_key'),
            config()->string('rooms.api_secret'),
        ));

        // The recorder of the live rooms (#1938, ADR 0094). Only an instance with its settings asks for it
        app()->singleton(Recorder::class, static fn (Application $app): HttpRecorder => new HttpRecorder(
            $app->make(HttpFactory::class),
            config()->string('recorder.url'),
            config()->string('recorder.secret'),
        ));

        // The film maker of the recordings (#1939). Only an instance with its settings asks for it
        app()->singleton(FilmMaker::class, static fn (Application $app): HttpFilmMaker => new HttpFilmMaker(
            $app->make(HttpFactory::class),
            config()->string('films.url'),
            config()->string('films.secret'),
        ));
        app()->singleton(FinishesFilms::class, FinishFilms::class);

        // Register singletons implementing contracts (cfr \App\Contracts)
        app()->singleton(VerifiesUsernameAvailability::class, VerifyUsernameAvailability::class);
        app()->singleton(CreatesCommunities::class, CreateCommunity::class);
        app()->singleton(DeletesCommunities::class, DeleteCommunity::class);
        app()->singleton(UpdatesCommunities::class, UpdateCommunity::class);
        app()->singleton(VerifiesCommunityNameAvailability::class, VerifyCommunityNameAvailability::class);
        app()->singleton(UpdatesAvatars::class, UpdateAvatar::class);
        app()->singleton(UpdatesOnlineStatus::class, UpdateOnlineStatus::class);
        app()->singleton(UpdatesMemberListVisibility::class, UpdateMemberListVisibility::class);
        app()->singleton(BlocksMembers::class, BlockMember::class);
        app()->singleton(DeletesMemberContent::class, DeleteMemberContent::class);
        app()->singleton(DeletesAccounts::class, DeleteUser::class);
        app()->singleton(ExportsUsers::class, ExportUser::class);
        app()->singleton(StartsConversations::class, StartConversation::class);
        app()->singleton(SendsDirectMessages::class, SendDirectMessage::class);
        app()->singleton(MarksConversationsAsRead::class, MarkConversationAsRead::class);
        app()->singleton(LeavesConversations::class, LeaveConversation::class);
        app()->singleton(ReadsPresenceChannels::class, ReverbPresenceChannels::class);
        // A takeover ends the live connections of the account (ADR 0059)
        app()->singleton(EndsLiveConnections::class, ReverbLiveConnections::class);
        // Reverb: every private channel is signed with the account, and a connection belongs to one account (ADR 0075)
        Broadcast::extend('reverb', static fn (Application $app, array $config): AccountBoundBroadcaster => new AccountBoundBroadcaster(
            $app->make(BroadcastManager::class)->pusher($config),
            (bool) ($config['jsonp'] ?? false),
        ));
        app()->singleton(CreatesCommunityResources::class, CreateCommunityResource::class);
        app()->bind(CapturesResourcePages::class, CaptureResourcePage::class);
        app()->singleton(UpdatesCommunityResources::class, UpdateCommunityResource::class);
        app()->singleton(DeletesCommunityResources::class, DeleteCommunityResource::class);
        app()->singleton(UpdatesModeratorPermissions::class, UpdateModeratorPermissions::class);
        app()->singleton(UpdatesCommunityJoinPolicy::class, UpdateCommunityJoinPolicy::class);
        app()->singleton(PausesJoins::class, PauseJoins::class);
        app()->singleton(UpdatesOnboarding::class, UpdateOnboarding::class);
        app()->singleton(UpdatesGettingStarted::class, UpdateGettingStarted::class);
        app()->singleton(UpdatesCommunityIndexing::class, UpdateCommunityIndexing::class);
        app()->singleton(JoinsCommunities::class, JoinCommunity::class);
        app()->singleton(LiftsCommunityJoinBlocks::class, LiftCommunityJoinBlock::class);
        app()->singleton(TransfersCommunityOwnership::class, TransferCommunityOwnership::class);
        app()->singleton(ExportsCommunities::class, ExportCommunity::class);
        app()->singleton(SendsMagicLinks::class, MagicLinks::class);
        app()->singleton(ConsumesMagicLinks::class, MagicLinks::class);
        app()->singleton(UpdatesCommunityMemberRoles::class, UpdateCommunityMemberRole::class);
        app()->singleton(RemovesCommunityMembers::class, RemoveCommunityMember::class);
        app()->singleton(LeavesCommunities::class, LeaveCommunity::class);
        app()->singleton(InvitesCommunityMembers::class, InviteCommunityMember::class);
        app()->singleton(CancelsCommunityInvitations::class, CancelCommunityInvitation::class);
        app()->singleton(CreatesAccessGroups::class, CreateAccessGroup::class);
        app()->singleton(UpdatesAccessGroups::class, UpdateAccessGroup::class);
        app()->singleton(DeletesAccessGroups::class, DeleteAccessGroup::class);
        app()->singleton(AddsAccessGroupMembers::class, AddAccessGroupMember::class);
        app()->singleton(ChangesAccessEnds::class, ChangeAccessEnd::class);
        app()->singleton(EndsAccessReasons::class, EndAccessReason::class);
        app()->singleton(RemovesAccessGroupMembers::class, RemoveAccessGroupMember::class);
        // The plans that an administrator of the instance gives by hand (#1910, ADR 0090)
        app()->singleton(GivesCommunityPlans::class, GiveCommunityPlan::class);
        app()->singleton(EndsCommunityPlans::class, EndCommunityPlan::class);
        // Invitations from a file (#1390, ADR 0061)
        app()->singleton(CreatesInvitationImports::class, CreateInvitationImport::class);
        app()->singleton(ConfirmsInvitationImports::class, ConfirmInvitationImport::class);
        app()->singleton(ResendsInvitationImports::class, ResendInvitationImport::class);
        app()->singleton(DeletesInvitationImports::class, DeleteInvitationImport::class);
        app()->singleton(SendsInvitationImportMails::class, SendInvitationImportMails::class);
        // The import of an audience file (#1396, ADR 0079)
        app()->singleton(ImportsAudiences::class, ImportAudience::class);
        // Invite links (#1391, ADR 0062)
        app()->singleton(CreatesInviteLinks::class, CreateInviteLink::class);
        app()->singleton(UpdatesInviteLinks::class, UpdateInviteLink::class);
        app()->singleton(DeletesInviteLinks::class, DeleteInviteLink::class);
        app()->singleton(JoinsCommunitiesThroughInviteLinks::class, JoinCommunityThroughInviteLink::class);
        // Member tags (#1389, ADR 0060)
        app()->singleton(CreatesMemberTags::class, CreateMemberTag::class);
        app()->singleton(UpdatesMemberTags::class, UpdateMemberTag::class);
        app()->singleton(DeletesMemberTags::class, DeleteMemberTag::class);
        app()->singleton(AddsMemberTagMembers::class, AddMemberTagMember::class);
        app()->singleton(RemovesMemberTagMembers::class, RemoveMemberTagMember::class);
        // A tag that the reader may not see answers 404 before the token abilities and the controller (here, not in a route
        // file: the cached routes do not keep a binding)
        Route::bind(ApiRoutes::PARAM_MEMBER_TAG, MemberTagsOfMembers::bindRoute(...));
        // A space that the reader may not read: the answer of a space that does not exist for a person who is not a member,
        // the refusal for a member, before any item of the space is read (SpaceAccess)
        Route::bind(ApiRoutes::PARAM_SPACE, SpaceAccess::bindRoute(...));
        // The space of a lock screen (#1421, ADR 0082): the same answers, on the lock screen routes only
        Route::bind(ApiRoutes::PARAM_LOCKED_SPACE, SpaceAccess::bindLocked(...));
        // A free preview (#1881, ADR 0086): each other page answers as one that does not exist
        Route::bind(ApiRoutes::PARAM_PREVIEW_PAGE, PreviewAccess::bindRoute(...));
        app()->singleton(SetsAccessGroupSpaceGroups::class, SetAccessGroupSpaceGroups::class);
        app()->singleton(SetsSpaceGroupAccessGroups::class, SetSpaceGroupAccessGroups::class);
        // Programs (#1861, ADR 0085)
        app()->singleton(CreatesPrograms::class, CreateProgram::class);
        app()->singleton(CreatesProgramsFromCourses::class, CreateProgramFromCourse::class);
        app()->singleton(UpdatesPrograms::class, UpdateProgram::class);
        app()->singleton(SavesProgramPaths::class, SaveProgramPath::class);
        app()->singleton(PublishesPrograms::class, PublishProgram::class);
        app()->singleton(UnpublishesPrograms::class, UnpublishProgram::class);
        app()->singleton(ArchivesPrograms::class, ArchiveProgram::class);
        app()->singleton(ReordersPrograms::class, ReorderPrograms::class);
        app()->singleton(DeletesPrograms::class, DeleteProgram::class);
        // The progress of a person in a program (#1864)
        app()->singleton(FollowsPrograms::class, FollowProgram::class);
        app()->singleton(MarksProgramSteps::class, MarkProgramSteps::class);
        app()->singleton(MarksStageResults::class, MarkStageResult::class);
        // A program that the reader does not see: the answer of a program that does not exist (ProgramAccess)
        Route::bind(ApiRoutes::PARAM_PROGRAM, ProgramAccess::bindRoute(...));
        // The cohorts of a program (#2062, ADR 0108), with the same answer for one that the reader does not know of (CohortAccess)
        app()->singleton(CreatesCohorts::class, CreateCohort::class);
        app()->singleton(UpdatesCohorts::class, UpdateCohort::class);
        app()->singleton(OpensCohorts::class, OpenCohort::class);
        app()->singleton(ClosesCohorts::class, CloseCohort::class);
        app()->singleton(SetsCohortHosts::class, SetCohortHosts::class);
        app()->singleton(OpensCohortSpaces::class, OpenCohortSpaces::class);
        app()->singleton(DeletesCohorts::class, DeleteCohort::class);
        app()->singleton(EntersCohorts::class, EnterCohort::class);
        app()->singleton(KeepsCohortPlaces::class, KeepCohortPlaces::class);
        Route::bind(ApiRoutes::PARAM_COHORT, CohortAccess::bindRoute(...));
        app()->singleton(AcceptsCommunityInvitations::class, AcceptCommunityInvitation::class);
        app()->singleton(SubscribesToNewsletter::class, SubscribeToNewsletter::class);
        app()->singleton(CreatesSpaceGroups::class, CreateSpaceGroup::class);
        app()->singleton(UpdatesSpaceGroups::class, UpdateSpaceGroup::class);
        app()->singleton(DeletesSpaceGroups::class, DeleteSpaceGroup::class);
        app()->singleton(ReordersSpaceGroups::class, ReorderSpaceGroups::class);
        app()->singleton(CreatesSpaces::class, CreateSpace::class);
        app()->singleton(UpdatesSpaces::class, UpdateSpace::class);
        app()->singleton(UpdatesSpaceLockScreens::class, UpdateSpaceLockScreen::class);
        app()->singleton(DeletesSpaces::class, DeleteSpace::class);
        app()->singleton(ReordersSpaces::class, ReorderSpaces::class);
        app()->singleton(CreatesPosts::class, CreatePost::class);
        app()->singleton(CreatesChatMessages::class, CreateChatMessage::class);
        app()->singleton(UpdatesChatMessages::class, UpdateChatMessage::class);
        app()->singleton(DeletesChatMessages::class, DeleteChatMessage::class);
        app()->singleton(MarksChatAsRead::class, MarkChatAsRead::class);
        app()->singleton(CreatesPages::class, CreatePage::class);
        app()->singleton(UpdatesPages::class, UpdatePage::class);
        app()->singleton(DeletesPages::class, DeletePage::class);
        app()->singleton(ReordersPages::class, ReorderPages::class);
        app()->singleton(TracksLessonProgress::class, TrackLessonProgress::class);
        app()->singleton(SetsFreePreviews::class, SetFreePreview::class);
        app()->singleton(SetsCommentsClosed::class, SetCommentsClosed::class);
        app()->singleton(SettlesLessonQuestions::class, SettleLessonQuestion::class);
        // Events of events spaces (#1513, ADR 0053)
        app()->singleton(CreatesEvents::class, CreateEvent::class);
        app()->singleton(UpdatesEvents::class, UpdateEvent::class);
        app()->singleton(SetsEventStates::class, SetEventState::class);
        app()->singleton(DeletesEvents::class, DeleteEvent::class);
        app()->singleton(DuplicatesEvents::class, DuplicateEvent::class);
        // The replay of an event (#1936, ADR 0096)
        app()->singleton(SavesReplays::class, SaveReplay::class);
        app()->singleton(RunsRooms::class, RunRoom::class);
        app()->singleton(JoinsRooms::class, JoinRoom::class);
        app()->singleton(ModeratesRooms::class, ModerateRoom::class);
        app()->singleton(RecordsRooms::class, RecordRoom::class);
        app()->singleton(RemovesReplays::class, RemoveReplay::class);
        app()->singleton(MakesNextReplays::class, MakeNextReplay::class);
        app()->singleton(TakesPeopleOut::class, TakePeopleOut::class);
        app()->singleton(AsksAboutReplays::class, AskAboutReplay::class);
        // The answers of members to events (#1515, ADR 0053)
        app()->singleton(AnswersEvents::class, AnswerEvent::class);
        // The planner of the notification emails (#1393, ADR 0084)
        app()->singleton(PlansNotificationMail::class, PlanNotificationMail::class);
        // The reminders of the events for the members who said Yes (#1482, ADR 0080)
        app()->singleton(RemindsEvents::class, RemindEvents::class);
        // Reports and moderation cases (#1394, ADR 0081)
        app()->singleton(ReportsContent::class, ReportContent::class);
        app()->singleton(WithdrawsReports::class, WithdrawReport::class);
        app()->singleton(ClosesModerationCases::class, CloseModerationCases::class);
        app()->singleton(DecidesModerationCases::class, DecideModerationCase::class);
        app()->singleton(UpdatesPosts::class, UpdatePost::class);
        app()->singleton(DeletesPosts::class, DeletePost::class);
        app()->singleton(PinsPosts::class, PinPost::class);
        app()->singleton(CreatesComments::class, CreateComment::class);
        app()->singleton(UpdatesComments::class, UpdateComment::class);
        app()->singleton(DeletesComments::class, DeleteComment::class);
        app()->singleton(TogglesReactions::class, ToggleReaction::class);
        app()->singleton(UploadsImages::class, UploadImage::class);
        app()->singleton(BuildsUploadSizes::class, BuildUploadSizes::class);
        app()->singleton(MeasuresUploads::class, MeasureUploads::class);
        app()->singleton(ChangesFileAddresses::class, ChangeFileAddresses::class);
        app()->singleton(ChecksPlaces::class, CheckPlace::class);
        app()->singleton(ListsPlaces::class, ListPlaces::class);
        app()->singleton(SettlesFiles::class, SettleFiles::class);
        app()->singleton(ComparesStorage::class, CompareStorage::class);
        app()->singleton(RendersContentAgain::class, RenderContentAgain::class);
        app()->singleton(BuildsSearch::class, BuildSearch::class);
        app()->singleton(SearchesTexts::class, SearchTexts::class);
        app()->singleton(SearchesCommunity::class, SearchCommunity::class);
        app()->singleton(LeavesMarkers::class, LeaveMarkers::class);
        app()->singleton(PrunesExpiredData::class, PruneExpiredData::class);
        // Course materials (#1336)
        app()->singleton(CreatesCourseMaterials::class, CreateCourseMaterial::class);
        app()->singleton(UpdatesCourseMaterials::class, UpdateCourseMaterial::class);
        app()->singleton(DeletesCourseMaterials::class, DeleteCourseMaterial::class);
        app()->singleton(ReordersCourseMaterials::class, ReorderCourseMaterials::class);
        // Lesson quizzes (#1335)
        app()->singleton(SavesQuizzes::class, SaveQuiz::class);
        app()->singleton(DeletesQuizzes::class, DeleteQuiz::class);
        app()->singleton(AttemptsQuizzes::class, AttemptQuiz::class);
        app()->singleton(PrunesMailingListContacts::class, PruneEmailOctopusContacts::class);
        // Notifications (#1474, ADR 0042)
        app()->singleton(Notifies::class, Notify::class);
        app()->singleton(ListsNotifications::class, ListNotifications::class);
        app()->singleton(MarksNotificationsSeen::class, MarkNotificationsSeen::class);
        app()->singleton(MarksNotificationsRead::class, MarkNotificationsRead::class);
        app()->singleton(PrunesNotifications::class, PruneNotifications::class);
        app()->singleton(FollowsThreads::class, FollowThreads::class);
        app()->singleton(ChoosesSpaceLevels::class, ChooseSpaceLevels::class);
        // Where I am (#1476, ADR 0048)
        app()->singleton(TracksSpaceVisits::class, TrackSpaceVisits::class);
        app()->singleton(BuildsCatchUp::class, BuildCatchUp::class);
        app()->singleton(UpdatesTimeZones::class, UpdateTimeZone::class);
        // A change of the email address applies after the new address is confirmed (#1706, ADR 0058)
        app()->singleton(ChangesEmailAddresses::class, ChangeEmailAddress::class);
        app()->singleton(UpdatesNotificationSettings::class, UpdateNotificationSettings::class);
        app()->singleton(RecordsLastVisits::class, RecordLastVisit::class);
        // Sign in with an OpenID Connect provider (#1385, ADR 0045)
        app()->singleton(ReadsOpenIdConnectIdentities::class, OpenIdConnectClient::class);
        app()->singleton(SignsInWithOpenIdConnect::class, SignInWithOpenIdConnect::class);
        app()->singleton(LinksIdentities::class, LinkIdentity::class);
        app()->singleton(UnlinksIdentities::class, UnlinkIdentity::class);
        app()->singleton(TakesOverUnverifiedAccounts::class, TakeOverUnverifiedAccount::class);
        app()->singleton(EndsOtherSessions::class, EndOtherSessions::class);
        // An account without a password confirms its deletion with a new sign-in (#1521, ADR 0052)
        app()->singleton(ConfirmsAccountDeletions::class, ConfirmAccountDeletion::class);
        // The entitlements of the sign-in provider feed the access groups (#1386, ADR 0047)
        app()->singleton(ReadsSubjectEntitlements::class, EntitlementsClient::class);
        app()->singleton(RefreshesEntitlements::class, RefreshEntitlements::class);
        app()->singleton(SyncsEntitlementRules::class, SyncEntitlementRules::class);
        app()->singleton(ReceivesEntitlementEvents::class, ReceiveEntitlementEvent::class);
        app()->singleton(SetsAccessGroupRules::class, SetAccessGroupRules::class);
        // Email delivery (#1477, ADR 0054): the count of sent mail, the usage of the provider and the budget of the month
        app()->singleton(RecordsSentEmails::class, RecordSentEmails::class);
        app()->singleton(ReadsMailUsage::class, ResendMailUsage::class);
        app()->singleton(ChecksMailBudgets::class, CheckMailBudget::class);
        // Bounces, complaints and the suppression of an address (#1478, ADR 0054)
        app()->singleton(ReceivesMailWebhooks::class, ReceiveMailWebhook::class);
        app()->singleton(RemovesProviderSuppressions::class, RemoveResendSuppression::class);
        app()->singleton(LiftsEmailSuppressions::class, LiftEmailSuppression::class);
        app()->singleton(StopsEmailGroups::class, StopEmailGroup::class);
        app()->singleton(UpdatesNotificationEmailSettings::class, UpdateNotificationEmailSettings::class);
        app()->singleton(PausesNotificationEmail::class, PauseNotificationEmail::class);
        app()->singleton(StopsCommunityEmail::class, StopCommunityEmail::class);

        // Public newsletter endpoint (#938): a few requests per minute and per IP address
        RateLimiter::for('newsletter', static function (Request $request) {
            return Limit::perMinute(Constants::WAITLIST_MAX_REQUESTS_PER_MINUTE)->by($request->ip());
        });

        // "Save a copy of the page" (ADR 0018): each capture fetches a site
        RateLimiter::for('captures', static function (Request $request) {
            return Limit::perMinute(Constants::CAPTURES_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // Chat messages (#1185): a burst is normal in a chat, a flood is not
        RateLimiter::for('messages', static function (Request $request) {
            return Limit::perMinute(Constants::CHAT_MESSAGES_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        RateLimiter::for('posts', static function (Request $request) {
            return Limit::perMinute(Constants::POSTS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        RateLimiter::for('events', static function (Request $request) {
            return Limit::perMinute(Constants::EVENTS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The state of an event (#1932): the form shows these words, with the time to wait
        RateLimiter::for('event-states', static function (Request $request) {
            return Limit::perMinute(Constants::EVENT_STATES_PER_MINUTE)->by(self::rateLimitKey($request))
                ->response(EventApiController::tooManyStates(...));
        });

        // Answers to events (#1515): a member changes their mind a few times, not hundreds of times
        RateLimiter::for('event-answers', static function (Request $request) {
            return Limit::perMinute(Constants::EVENT_ANSWERS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // Reports of content per member (#1394, ADR 0081). ReportContent counts the daily limit of a community itself: only a
        // stored report counts there
        RateLimiter::for('reports', static function (Request $request) {
            return Limit::perMinute(Constants::REPORTS_PER_MINUTE)->by(self::rateLimitKey($request))
                // The dialog of a report shows these words (6.2 of the reports design)
                ->response(ReportApiController::tooManyInAMinute(...));
        });

        // The calendar files of events (#1515): per member, like the answers
        RateLimiter::for('calendar-files', static function (Request $request) {
            return Limit::perMinute(Constants::CALENDAR_FILES_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        RateLimiter::for('comments', static function (Request $request) {
            return Limit::perMinute(Constants::COMMENTS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        RateLimiter::for('reactions', static function (Request $request) {
            return Limit::perMinute(Constants::REACTIONS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        RateLimiter::for('uploads', static function (Request $request) {
            return Limit::perMinute(Constants::UPLOADS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The search of a community (#123, ADR 0099): one budget for its three routes and its page
        RateLimiter::for('searches', static function (Request $request) {
            return Limit::perMinute(Constants::SEARCHES_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // Each start or end of a sign-in with the OpenID Connect provider calls it (#1385, ADR 0045): per IP address
        RateLimiter::for('oidc', static function (Request $request) {
            return Limit::perMinute(Constants::OIDC_REQUESTS_PER_MINUTE)->by('oidc:'.$request->ip());
        });

        // The change calls of the sign-in provider (#1386, ADR 0047): per IP address
        RateLimiter::for('oidc-entitlements', static function (Request $request) {
            return Limit::perMinute(Constants::OIDC_ENTITLEMENT_EVENTS_PER_MINUTE)->by('oidc-entitlements:'.$request->ip());
        });

        // The live rooms (#1931): per member, and the calls of the media server per IP address
        RateLimiter::for('room-places', static function (Request $request) {
            return $request->has('group')
                ? Limit::perMinute(Constants::ROOM_GROUP_PLACES_PER_MINUTE)->by('group:'.self::rateLimitKey($request))
                : Limit::perMinute(Constants::ROOM_PLACES_PER_MINUTE)->by(self::rateLimitKey($request));
        });
        RateLimiter::for('room-cameras', static function (Request $request) {
            return Limit::perMinute(Constants::ROOM_CAMERAS_PER_MINUTE)->by(self::rateLimitKey($request));
        });
        RateLimiter::for('room-answers', static function (Request $request) {
            return Limit::perMinute(Constants::ROOM_ANSWERS_PER_MINUTE)->by(self::rateLimitKey($request));
        });
        RateLimiter::for('room-recordings', static function (Request $request) {
            return Limit::perMinute(Constants::ROOM_RECORDINGS_PER_MINUTE)->by(self::rateLimitKey($request));
        });
        RateLimiter::for('room-people', static function (Request $request) {
            return Limit::perMinute(Constants::ROOM_PEOPLE_PER_MINUTE)->by(self::rateLimitKey($request));
        });
        RateLimiter::for('rooms-webhook', static function (Request $request) {
            return Limit::perMinute(Constants::ROOMS_WEBHOOK_EVENTS_PER_MINUTE)->by('rooms-webhook:'.$request->ip());
        });

        // The calls of the mail provider to its webhook (#1478, ADR 0054): per IP address
        RateLimiter::for('mail-webhook', static function (Request $request) {
            return Limit::perMinute(Constants::MAIL_WEBHOOK_EVENTS_PER_MINUTE)->by('mail-webhook:'.$request->ip());
        });

        // The removals of an address from the list of the mail provider (#1478, ADR 0054): per address, an hour and a day.
        // App\Support\ProviderRemovals reads it with the address, not with a request
        RateLimiter::for(ProviderRemovals::LIMITER, static fn (string $address) => ProviderRemovals::limits($address));

        // The stop link of a notification email (#1478): per IP address for its three routes together, never per account (a
        // stranger with bad links would use up the limit of another person). A mailbox provider sends the one-click stops of
        // many members from one address, so that number is high, and each link has a low one (#1393, ADR 0084)
        RateLimiter::for('mail-stop', static function (Request $request) {
            return [
                Limit::perMinute(Constants::MAIL_STOP_PER_ADDRESS_PER_MINUTE)->by('mail-stop:'.$request->ip()),
                Limit::perMinute(Constants::MAIL_STOP_PER_LINK_PER_MINUTE)->by('mail-stop-link:'.hash('sha256', (string) $request->getQueryString())),
            ];
        });

        // "Try this address again" (#1478): once an hour per account
        RateLimiter::for('mail-suppression', static function (Request $request) {
            return Limit::perHour(1)->by('mail-suppression:'.self::rateLimitKey($request));
        });

        // The use of a sign-in link (#703): per IP address, never with a value of the request
        RateLimiter::for('magic-link', static function (Request $request) {
            return Limit::perMinute(5)->by('magic-link:'.$request->ip());
        });

        // Each request of the sign-in link form can send an email: the numbers of the password reset form, per address and
        // IP, and 20 an hour per IP alone (documentation/architecture/backend.md). The use of a link has `magic-link`
        RateLimiter::for('sign-in-link', static function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(5)->by(mb_strtolower(is_string($email) ? $email : '').'|'.$request->ip()),
                Limit::perHour(Constants::SIGN_IN_LINKS_PER_IP_PER_HOUR)->by('ip|'.$request->ip()),
            ];
        });

        // Each request of the sign-up form can send an email (ADR 0065): the numbers of the password reset form, per address
        // and IP, and 20 an hour per IP alone
        RateLimiter::for('sign-up', static function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(5)->by(mb_strtolower(is_string($email) ? $email : '').'|'.$request->ip()),
                Limit::perHour(Constants::SIGN_UPS_PER_IP_PER_HOUR)->by('ip|'.$request->ip()),
            ];
        });

        // The use of the link of a sign-up (ADR 0065): per IP address, as the use of a sign-in link
        RateLimiter::for('sign-up-link', static function (Request $request) {
            return Limit::perMinute(Constants::SIGN_UP_LINKS_PER_MINUTE)->by('sign-up-link:'.$request->ip());
        });

        // The page of a password reset checks a link (documentation/architecture/backend.md): per IP address, the numbers of
        // the use of a sign-up link
        RateLimiter::for('password-update', static function (Request $request) {
            return Limit::perMinute(Constants::PASSWORD_UPDATES_PER_MINUTE)->by('password-update:'.$request->ip());
        });

        // Each request of the password reset form can send an email: the numbers of the sign-in link, per address and IP,
        // and 20 an hour per IP alone, which one person never reaches
        RateLimiter::for('password-reset', static function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(5)->by(mb_strtolower(is_string($email) ? $email : '').'|'.$request->ip()),
                Limit::perHour(Constants::PASSWORD_RESETS_PER_IP_PER_HOUR)->by('ip|'.$request->ip()),
            ];
        });

        // Each invitation sends an email (#1242)
        RateLimiter::for('invitations', static function (Request $request) {
            return Limit::perMinute(Constants::INVITATIONS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The add and the remove of a member of an access group (ADR 0025), by hand or by a sync: one limit for both
        RateLimiter::for('access-group-members', static function (Request $request) {
            return Limit::perMinute(Constants::ACCESS_GROUP_MEMBER_CHANGES_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The add and the remove of a member tag on a member (ADR 0060): one limit for both
        RateLimiter::for('member-tag-members', static function (Request $request) {
            return Limit::perMinute(Constants::MEMBER_TAG_MEMBER_CHANGES_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The upload, the confirm and the send again of an import of invitations from a file (#1390, ADR 0061)
        RateLimiter::for('invitation-imports', static function (Request $request) {
            return Limit::perMinute(Constants::INVITATION_IMPORTS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        RateLimiter::for('name-checks', static function (Request $request) {
            return Limit::perMinute(Constants::NAME_CHECKS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // A person joins an open community (#1486)
        RateLimiter::for('joins', static function (Request $request) {
            return Limit::perMinute(Constants::JOINS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The reads of an invite link (#1391, ADR 0062): its page and the API read of the person, per account or per IP address
        // of a visitor. The join itself uses `joins`
        RateLimiter::for('invite-links', static function (Request $request) {
            return Limit::perMinute(Constants::INVITE_LINK_READS_PER_MINUTE)->by(self::rateLimitKey($request));
        });
        // The address of an invite link, which sends to its page: a limiter of its own, so that one opening counts once here
        // and once in `invite-links`
        RateLimiter::for('invite-link-openings', static function (Request $request) {
            return Limit::perMinute(Constants::INVITE_LINK_READS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The question about a new owner of a community checks the password of the owner (#1339). Per session or per API
        // token, as the tries of the password (App\Support\PasswordTries): the requests of one credential never close the
        // route for another session of the account
        RateLimiter::for('ownership-transfers', static function (Request $request) {
            return Limit::perMinute(Constants::OWNERSHIP_TRANSFERS_PER_MINUTE)->by(self::credentialLimitKey($request));
        });

        // The creation of an API token and the change of its abilities (ADR 0022): per account
        RateLimiter::for('api-tokens', static function (Request $request) {
            return Limit::perMinute(Constants::API_TOKEN_CHANGES_PER_MINUTE)->by('api-tokens:'.self::rateLimitKey($request));
        });

        // A link that confirms a sensitive action of a signed-in account (ADR 0078): per account, never per IP address or with a
        // value of the request
        RateLimiter::for('proof-links', static function (Request $request) {
            $key = 'proof-links:'.self::rateLimitKey($request);

            return [
                Limit::perMinute(Constants::PROOF_LINKS_PER_MINUTE)->by($key.':minute'),
                Limit::perHour(Constants::PROOF_LINKS_PER_HOUR)->by($key.':hour'),
            ];
        });

        // The deletion of the own account through the API checks the password (#1492). Per session or per API token too
        RateLimiter::for('account-deletions', static function (Request $request) {
            return Limit::perMinute(Constants::ACCOUNT_DELETIONS_PER_MINUTE)->by(self::credentialLimitKey($request));
        });

        // The link of a change of the email address (#1706, ADR 0058): send it again, cancel the change, open the link. One
        // budget for the web and the API, which the profile form shares for each change of the address: a new link is a mail
        RateLimiter::for(EmailChangeBudget::LIMITER, static fn (Request $request) => EmailChangeBudget::limit($request));

        // Quiz attempts (#1335): the server grades each one
        RateLimiter::for('quiz-attempts', static function (Request $request) {
            return Limit::perMinute(Constants::QUIZ_ATTEMPTS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The API reads that visitors may call (#1387, ADR 0044): per IP address, for requests without an account. A signed-in
        // request keeps the behaviour that it had before these routes accepted visitors
        RateLimiter::for('public-reads', static function (Request $request) {
            return $request->user() instanceof User
                ? Limit::none()
                : Limit::perMinute(Constants::PUBLIC_READS_PER_MINUTE)->by('ip:'.$request->ip());
        });

        // Every route of the API (ADR 0073): per account, the reads and the writes apart, or per IP address for a visitor. A
        // route with a limiter of its own keeps it too. A token shares the count of its account. A read marker
        // (ApiRoutes::READ_MARKERS) counts as a read: the pages send one as the member reads. The parts of a stored film
        // (#1937) are counted apart: a player asks for hundreds of them
        RateLimiter::for('api', static function (Request $request) {
            $user = $request->user();
            if (! $user instanceof User) {
                return Limit::perMinute(Constants::PUBLIC_READS_PER_MINUTE)->by('ip:'.$request->ip());
            }

            $route = $request->route();
            $uri = $route instanceof RoutingRoute ? $route->uri() : '';
            if ($uri === ApiRoutes::BASE_PATH.'/'.ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY_FILM) {
                return Limit::perMinute(Constants::REPLAY_FILM_PARTS_PER_MINUTE)->by('film:user:'.$user->id);
            }
            $isReadMarker = str_starts_with($uri, ApiRoutes::BASE_PATH.'/')
                && in_array(substr($uri, strlen(ApiRoutes::BASE_PATH) + 1), ApiRoutes::READ_MARKERS, true);

            return $isReadMarker || in_array($request->getRealMethod(), ['GET', 'HEAD'], true)
                ? Limit::perMinute(Constants::API_READS_PER_MINUTE)->by('read:user:'.$user->id)
                : Limit::perMinute(Constants::API_WRITES_PER_MINUTE)->by('write:user:'.$user->id);
        });

        // The pages that visitors read (ADR 0073): per IP address for a request without an account. A signed-in request is
        // not counted here
        RateLimiter::for('public-pages', static function (Request $request) {
            return $request->user() instanceof User
                ? Limit::none()
                : Limit::perMinute(Constants::PUBLIC_PAGES_PER_MINUTE)->by('ip:'.$request->ip());
        });

        // The OpenAPI document (ADR 0073): every route answers 429 over its limit, and a write whose body is larger than
        // 1 MB answers 413, except on the upload routes
        Scramble::configure()->withOperationTransformers(static function (Operation $operation, RouteInfo $routeInfo): void {
            $codes = array_map(static fn ($response) => $response instanceof OpenApiResponse ? $response->code : null, $operation->responses ?? []);
            if (! in_array(429, $codes, true)) {
                $operation->addResponse(OpenApiResponse::make(429)->setDescription('Too many requests: the limit of this route or of the API, per account (reads and writes apart) or per IP address for a visitor. Retry after the seconds of the Retry-After header'));
            }
            // A feature that an operator can switch off (#1908, ADR 0087): the document describes the product, so its routes are
            // always there, and each one says it
            if (preg_grep('/^feature:/', $routeInfo->route->gatherMiddleware()) !== []) {
                $operation->description(trim($operation->description."\n\n404 when the instance has this feature off (`GET /features`)."));
                if (! in_array(404, $codes, true)) {
                    $operation->addResponse(OpenApiResponse::make(404)->setDescription('The instance has this feature off'));
                }
            }
            // A route that saves a new text takes the key of the text (#1981)
            if (TextKey::isAmong($routeInfo->reflectionAction()?->getParameters() ?? [])) {
                /** @var Schema $string */
                $string = Schema::fromType(new StringType);
                $operation->addParameters([Parameter::make(TextKey::HEADER, 'header')->setSchema($string)->description('A key that you make for each text (1 to '.TextKey::MAX_LENGTH.' letters, digits or signs, without a space; a UUID for example). When the answer gets lost, send the same text with the same key again: the answer is the item of the first try, as it is now, and nothing is saved again. A try that failed does not use the key. A key counts for '.TextKey::HOURS.' hours and for your account. Without it, each request saves a new item')]);
                $operation->addResponse(OpenApiResponse::make(409)->setDescription('The key was used for another text, or its item is gone. Nothing was saved. `metadata.saved_cuid` is the cuid that the first try gave, when the item is there and you can read it. Use a new key to save this text too'));
            }
            $method = strtoupper($operation->method);
            $request = Request::create('/'.$routeInfo->route->uri(), $method);
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && ! EnsureRequestIsJson::isUploadRoute($request) && ! in_array(413, $codes, true)) {
                $operation->addResponse(OpenApiResponse::make(413)->setDescription('The body of the request is larger than 1 MB'));
            }
        });

        // Notification mail (#1477, ADR 0054): job middleware of App\Mail\NotificationMail. One key for every mail worker, so
        // that two workers share the count. The closure gets the job, not a request
        RateLimiter::for('mail', static function (object $job) {
            $perSecond = MailSettings::ratePerSecond();

            return $perSecond === 0 ? Limit::none() : Limit::perSecond($perSecond)->by('mail');
        });

        RateLimiter::for('markdown-preview', static function (Request $request) {
            return Limit::perMinute(Constants::MARKDOWN_PREVIEWS_PER_MINUTE)->by(self::rateLimitKey($request));
        });

        // The member directory and the API list of the members (#148, ADR 0056): one budget for both, apart from the one of
        // the Markdown preview. A request is counted after its answer, and an answer of the directory that read no member
        // list (a reload for another prop of the page) is not counted. A request over the limit answers 429 in every case
        RateLimiter::for('member-lists', static function (Request $request) {
            return Limit::perMinute(Constants::MEMBER_LISTS_PER_MINUTE)
                ->by(self::rateLimitKey($request))
                ->after(static fn (): bool => $request->attributes->get(MemberController::NO_MEMBER_LIST_ATTRIBUTE) !== true);
        });

        // Enable strict mode during development
        Model::shouldBeStrict(! app()->isProduction());

        // Always prevent lazy loading
        Model::preventLazyLoading();

        // But in production, log the violation instead of throwing an exception.
        if ($this->app->isProduction()) {
            Model::handleLazyLoadingViolationUsing(function ($model, $relation) {
                $class = get_class($model);

                info("Attempted lazy loading [{$relation}] on model [{$class}].");
            });
        }
    }

    /**
     * A rate limit that counts per credential of the request: the session or the API token of a member
     * (App\Support\RequestCredential), or the IP address of a visitor.
     */
    private static function credentialLimitKey(Request $request): string
    {
        $user = $request->user();

        return $user instanceof User ? RequestCredential::keyOf($request, $user) : 'ip:'.$request->ip();
    }

    /**
     * Rate limits count per member, or per IP address for visitors.
     */
    private static function rateLimitKey(Request $request): string
    {
        $user = $request->user();

        return $user instanceof User ? 'user:'.$user->id : 'ip:'.$request->ip();
    }
}
