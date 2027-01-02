<?php

namespace App\Support;

use App\ApiRoutes;
use App\Console\Commands\CheckPlansCommand;
use App\Console\Commands\EndPlanCommand;
use App\Console\Commands\FinishFilmsCommand;
use App\Console\Commands\GivePlanCommand;
use App\Console\Commands\RoomsIdleCommand;
use App\Console\Commands\RoomsSettleCommand;
use App\Console\Commands\SettlePlansCommand;
use App\Console\Commands\ShowPlansCommand;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiModeratorPermission;
use App\Enums\KnowiiNotificationKind;
use App\Events\Cohorts\CohortChanged;
use App\Events\Events\RoomEnded;
use App\Events\Events\RoomGroupsChanged;
use App\Events\Programs\ProgramsChanged;
use App\Jobs\AdvanceRecording;
use App\Jobs\CheckRecordingParts;
use App\Jobs\CheckRoomPlaces;
use App\Jobs\EndRooms;
use App\Jobs\HoldFilmsBack;
use App\Jobs\TellAboutCohort;
use App\Jobs\TellAboutFilms;
use App\Mail\CohortNews;
use App\Mail\PlanNotice;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\CommunityPlanGrant;
use App\Models\MemberAlert;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\RoomSession;
use Closure;

/**
 * What belongs to each feature that an instance can switch off (#1908, ADR 0087): one list for each feature. The tests walk it
 * with the switch off (tests/Feature/FeatureSwitchTest.php), and fail when a route, a job, a command, a mail or an event of a
 * feature is not in it. A slice that adds a part to a feature adds it here.
 */
final readonly class FeatureParts
{
    /**
     * @param  list<string>  $pages  The names of the routes of routes/web.php
     * @param  list<string>  $apiPaths  The addresses of routes/api.php (ApiRoutes)
     * @param  list<string>  $apiPathsWhileOff  The addresses that stay while the feature is off: a person takes back what the instance holds of them
     * @param  list<class-string>  $jobs  They ask at the start of the run and end
     * @param  list<class-string>  $commands  The same. Not the ones that end an access, end a payment or delete old data
     * @param  list<class-string>  $alsoWhileOff  The jobs and commands that end what is open, so they run also while the feature is off
     * @param  list<class-string>  $operatorCommands  An operator runs them by hand, with arguments. While the feature is off they say so and read no data of it
     * @param  list<class-string>  $checksBeforeOn  An operator runs them by hand before the feature comes on, to see what it changes. While it is off they say so, read the communities, and write nothing
     * @param  list<class-string>  $mails  The emails that are sent for an act of the feature, so none goes while it is off
     * @param  list<class-string>  $events  The live events: `broadcastWhen()` asks
     * @param  list<KnowiiNotificationKind>  $notificationKinds
     * @param  list<KnowiiMailKind>  $mailKinds
     * @param  list<string>  $abilities  The abilities of an API token
     * @param  list<KnowiiModeratorPermission>  $rights
     * @param  list<string>  $words  The words, in small letters, that mark a route or a class as a part of the feature
     * @param  (Closure(): bool)|null  $holdsPersonalData  Whether the instance stores personal data of the feature
     */
    private function __construct(
        public array $pages = [],
        public array $apiPaths = [],
        public array $apiPathsWhileOff = [],
        public array $jobs = [],
        public array $commands = [],
        public array $alsoWhileOff = [],
        public array $operatorCommands = [],
        public array $checksBeforeOn = [],
        public array $mails = [],
        public array $events = [],
        public array $notificationKinds = [],
        public array $mailKinds = [],
        public array $abilities = [],
        public array $rights = [],
        public array $words = [],
        private ?Closure $holdsPersonalData = null,
    ) {}

    public static function of(KnowiiFeature $feature): self
    {
        return match ($feature) {
            // Programs (#1861, ADR 0085)
            KnowiiFeature::Programs => new self(
                pages: ['my-programs.index', 'programs.index', 'programs.create', 'programs.show', 'programs.edit', 'programs.continue', 'programs.cohort', 'programs.cohort.host', 'programs.cohort.create', 'programs.cohort.edit'],
                apiPaths: [
                    ApiRoutes::USER_PROGRAMS,
                    ApiRoutes::COMMUNITY_PROGRAMS,
                    ApiRoutes::COMMUNITY_PROGRAMS_REORDER,
                    ApiRoutes::COMMUNITY_PROGRAM_FROM_COURSE,
                    ApiRoutes::COMMUNITY_PROGRAM,
                    ApiRoutes::COMMUNITY_PROGRAM_PATH,
                    ApiRoutes::COMMUNITY_PROGRAM_PUBLISH,
                    ApiRoutes::COMMUNITY_PROGRAM_UNPUBLISH,
                    ApiRoutes::COMMUNITY_PROGRAM_ARCHIVE,
                    ApiRoutes::COMMUNITY_PROGRAM_CHECK,
                    ApiRoutes::COMMUNITY_PROGRAM_TARGETS,
                    ApiRoutes::COMMUNITY_PROGRAM_TARGETS_AT,
                    ApiRoutes::COMMUNITY_PROGRAM_TARGET_COURSE,
                    ApiRoutes::COMMUNITY_PROGRAM_ENROLMENT,
                    ApiRoutes::COMMUNITY_PROGRAM_STEP_MARK,
                    ApiRoutes::COMMUNITY_PROGRAM_STAGE_MARKS,
                    ApiRoutes::COMMUNITY_PROGRAM_STAGE_RESULT,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORTS,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_OPEN,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_CLOSE,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_HOSTS,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORTS_CHECK,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_CHECK,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_OPEN_SPACES,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PEOPLE,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PERSON,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACES,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACE,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_ENTRY,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE,
                ],
                events: [ProgramsChanged::class],
                abilities: ['programs:read', 'programs:write'],
                words: ['program'],
                holdsPersonalData: static fn (): bool => ProgramEnrolment::query()->exists() || ProgramMark::query()->exists(),
            ),
            // Live rooms (#1931, ADR 0092)
            KnowiiFeature::Rooms => new self(
                pages: ['rooms.webhook'],
                apiPaths: [
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_SESSIONS,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_END,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_UNUSED_PLACE,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PERSON,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_HANDS,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_GROUPS,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP,
                    ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_ANSWER,
                ],
                jobs: [CheckRoomPlaces::class],
                events: [RoomEnded::class, RoomGroupsChanged::class],
                alsoWhileOff: [EndRooms::class, RoomsIdleCommand::class, RoomsSettleCommand::class],
                abilities: ['rooms:join', 'rooms:run'],
                words: ['room'],
                holdsPersonalData: static fn (): bool => RoomSession::query()->exists(),
            ),
            // The recordings of the live rooms (#1939, ADR 0094 and 0095). They use the abilities of the rooms
            KnowiiFeature::Recordings => new self(
                apiPaths: [ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING, ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_RECORDING_SKIP, ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_ANSWER],
                apiPathsWhileOff: [ApiRoutes::USER_RECORDINGS, ApiRoutes::USER_RECORDING, ApiRoutes::USER_RECORDING_REQUESTS],
                alsoWhileOff: [AdvanceRecording::class, CheckRecordingParts::class, FinishFilmsCommand::class, HoldFilmsBack::class, TellAboutFilms::class],
                notificationKinds: [KnowiiNotificationKind::EventRecording],
                words: ['recording', 'films'],
                // A stored film (#1937) shows the people of a session
                holdsPersonalData: static fn (): bool => Recording::query()->exists() || Replay::query()->whereNotNull('path')->exists() || ReplayRequest::query()->exists(),
            ),
            // The cohorts of a program (#2062, ADR 0108). They use the abilities of the programs
            KnowiiFeature::Cohorts => new self(
                pages: ['programs.cohort', 'programs.cohort.host', 'programs.cohort.create', 'programs.cohort.edit'],
                apiPaths: [
                    ApiRoutes::COMMUNITY_PROGRAM_COHORTS,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_OPEN,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_CLOSE,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_HOSTS,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORTS_CHECK,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_CHECK,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_OPEN_SPACES,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PEOPLE,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PERSON,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACES,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACE,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_ENTRY,
                    ApiRoutes::COMMUNITY_PROGRAM_COHORT_PLACE_DECLINE,
                    ApiRoutes::USER_COHORTS,
                ],
                notificationKinds: [KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost, KnowiiNotificationKind::CohortTakenOut],
                mailKinds: [KnowiiMailKind::Cohorts],
                mails: [CohortNews::class],
                jobs: [TellAboutCohort::class],
                events: [CohortChanged::class],
                words: ['cohort'],
                holdsPersonalData: static fn (): bool => CohortHost::query()->exists() || CohortMember::query()->exists() || CohortPlace::query()->exists(),
            ),
            // Not built yet: the words find the first part that comes without its line here
            KnowiiFeature::Payments => new self(words: ['payment', 'purchase', 'affiliat']),
            // The plans of the communities (#1910, ADR 0090)
            KnowiiFeature::Plans => new self(
                commands: [SettlePlansCommand::class],
                operatorCommands: [EndPlanCommand::class, GivePlanCommand::class, ShowPlansCommand::class],
                checksBeforeOn: [CheckPlansCommand::class],
                mails: [PlanNotice::class],
                pages: ['communities.plan'],
                apiPaths: [ApiRoutes::COMMUNITY_PLAN, ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANTS, ApiRoutes::INSTANCE_COMMUNITY_PLAN_GRANT],
                // The routes of the administrators of the instance: all of them are about the plans so far
                abilities: InstanceAdministrators::ABILITIES,
                words: ['plan', 'instance:'],
                // Which administrator gave a plan or ended it, and the reasons that they wrote. And the notifications about the members, with
                // their emails: the messages stay while the plans are off
                holdsPersonalData: static fn (): bool => CommunityPlanGrant::query()->exists() || MemberAlert::query()->exists(),
            ),
            KnowiiFeature::CommunityList, KnowiiFeature::CustomDomain, KnowiiFeature::Branding => new self,
        };
    }

    /**
     * Whether the instance stores personal data of the feature, also while it is off: the legal texts then tell about it
     */
    public function holdsPersonalData(): bool
    {
        return $this->holdsPersonalData !== null && ($this->holdsPersonalData)();
    }

    /**
     * The abilities of an API token that belong to a feature that this instance does not have
     *
     * @return list<string>
     */
    public static function abilitiesOff(): array
    {
        return array_merge(...array_map(
            static fn (KnowiiFeature $feature): array => Features::exists($feature) ? [] : self::of($feature)->abilities,
            KnowiiFeature::cases(),
        ));
    }
}
