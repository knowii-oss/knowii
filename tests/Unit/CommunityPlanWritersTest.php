<?php

/*
 * One class writes the plan of a community, and a plan never decides who reads (#1910, ADR 0090)
 */

/**
 * The files of the application whose code holds the expression, without the comments
 *
 * @return list<string>
 */
function planFilesThatHold(string $expression): array
{
    $root = dirname(__DIR__, 2);
    $files = [];
    foreach (['app', 'bootstrap', 'routes', 'resources/views'] as $place) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$place, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), 'bootstrap/cache')) {
                continue;
            }
            $code = implode('', array_map(
                static fn (PhpToken $token): string => in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token->text,
                PhpToken::tokenize((string) file_get_contents($file->getPathname())),
            ));
            if (preg_match($expression, $code) === 1) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($files);

    return $files;
}

test('only these files name the plan of a community', function () {
    // An allow list. A policy, a rule about who reads a space and a task that deletes data are never in it
    expect(planFilesThatHold('/\b(plan_key|kept_plan_key|plan_lost_on|CommunityPlanGrant|community_plan_grants)\b/'))->toBe([
        // The two exports: what is kept about a community, and about a person who gave a plan
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Plans/EndCommunityPlan.php',
        'app/Actions/Plans/GiveCommunityPlan.php',
        'app/Actions/Users/ExportUser.php',
        'app/Console/Commands/EndPlanCommand.php',
        'app/Console/Commands/ShowPlansCommand.php',
        'app/Contracts/Plans/EndsCommunityPlans.php',
        'app/Contracts/Plans/GivesCommunityPlans.php',
        // The routes of the administrators of the instance: who gave which plan
        'app/Http/Controllers/API/InstancePlanGrantApiController.php',
        'app/Http/Resources/CommunityPlanGrantResource.php',
        'app/Mail/PlanNotice.php',
        'app/Models/Community.php',
        'app/Models/CommunityPlanGrant.php',
        'app/Support/CommunityPlan.php',
        // What the managers read about their plan
        'app/Support/CommunityPlanPage.php',
        // Whether the instance stores personal data of the plans, for the legal texts
        'app/Support/FeatureParts.php',
        'app/Support/GivenPlans.php',
        'app/Support/InstancePlans.php',
        'app/Support/PlanMailWords.php',
        // How many communities have a plan that gets smaller, and which ones a new file closes something for (`plans:check`)
        'app/Support/Plans/PlansCheck.php',
        'app/Support/Plans/PlansPreview.php',
    ]);
});

test('only these files ask for a plan: a rule about who reads never does', function () {
    // An allow list. Everything else asks Features, which answers with a feature or a number
    expect(planFilesThatHold('/\b(CommunityPlan|Plans|Plan|PlansCheck|PlansFile)::|\buse App.Support.(CommunityPlan|Plans.\w+);/'))->toBe([
        'app/Actions/Communities/CreateCommunity.php',
        'app/Actions/Communities/ExportCommunity.php',
        'app/Actions/Plans/EndCommunityPlan.php',
        'app/Actions/Plans/GiveCommunityPlan.php',
        'app/Console/Commands/CheckPlansCommand.php',
        'app/Console/Commands/HealthCheckCommand.php',
        'app/Console/Commands/SettlePlansCommand.php',
        'app/Console/Commands/ShowPlansCommand.php',
        'app/Support/CommunityPlan.php',
        'app/Support/CommunityPlanPage.php',
        'app/Support/Features.php',
        'app/Support/GivenPlans.php',
        'app/Support/InstancePlans.php',
        // What a new community is: it has no row to ask Features about yet, and it starts on the first plan
        'app/Support/PlanGate.php',
        'app/Support/PlanMailWords.php',
        // Which plan has it, in the refusal for the owner and the admins
        'app/Support/PlanRefusals.php',
        'app/Support/Plans/Plan.php',
        'app/Support/Plans/Plans.php',
        'app/Support/Plans/PlansCheck.php',
        'app/Support/Plans/PlansPreview.php',
    ]);
});

test('only the commands of the server act without a person', function () {
    // A request always has one: a controller calls give() and end(), which ask who it is
    expect(planFilesThatHold('/\b(give|end)FromTheServer\(/'))->toBe([
        'app/Actions/Plans/EndCommunityPlan.php',
        'app/Actions/Plans/GiveCommunityPlan.php',
        'app/Console/Commands/EndPlanCommand.php',
        'app/Console/Commands/GivePlanCommand.php',
        'app/Contracts/Plans/EndsCommunityPlans.php',
        'app/Contracts/Plans/GivesCommunityPlans.php',
    ]);
});

test('only one class writes the plan, and only the acts of an administrator write what they gave', function () {
    // The model only says that the day is a date
    expect(planFilesThatHold('/(plan_key|kept_plan_key|plan_lost_on)[\'"]?\s*(=>(?! .date.)|=(?![=>]))/'))->toBe([
        // The plan of the row of `community_plan_grants`
        'app/Actions/Plans/GiveCommunityPlan.php',
        'app/Support/CommunityPlan.php',
    ])
        // What was kept, and since when, is of the one class
        ->and(planFilesThatHold('/(kept_plan_key|plan_lost_on)[\'"]?\s*(=>(?! .date.)|=(?![=>]))/'))->toBe(['app/Support/CommunityPlan.php'])
        // Also a write through a row that was read before
        ->and(array_values(array_intersect(planFilesThatHold('/\b(CommunityPlanGrant|community_plan_grants|planGrants)\b/'), planFilesThatHold('/->(create|insert|insertGetId|update|updateOrCreate|firstOrCreate|delete|save|saveQuietly|upsert|forceDelete|forceFill)\(/'))))->toBe([
            'app/Actions/Plans/EndCommunityPlan.php',
            'app/Actions/Plans/GiveCommunityPlan.php',
            // It has the relation, and writes other rows
            'app/Models/Community.php',
            'app/Support/CommunityPlan.php',
        ])
        ->and(planFilesThatHold('/\bCommunityPlan::(settle|start|settleAll)\(/'))->toBe([
            'app/Actions/Communities/CreateCommunity.php',
            'app/Actions/Plans/EndCommunityPlan.php',
            'app/Actions/Plans/GiveCommunityPlan.php',
            'app/Console/Commands/SettlePlansCommand.php',
        ]);
});

test('one class reads the file of the plans', function () {
    expect(planFilesThatHold('/config\([^)]*[\'"]plans\b/'))->toBe(['app/Support/Plans/Plans.php'])
        // It puts the next file in place for one question (`plans:check`)
        ->and(planFilesThatHold('/(config\(\)->|\bConfig::)\w+\([\'"]plans\b/'))->toBe(['app/Support/Plans/Plans.php'])
        ->and(planFilesThatHold('/\bPlans::during\(/'))->toBe(['app/Support/Plans/PlansPreview.php']);
});
