import type { Community, CommunityPlan } from '@knowii/common';
import { COMMUNITY_SETTINGS_URL, COMMUNITY_URL, useTypedPage } from '@knowii/common';
import { FaCheck, FaGear } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import {
  actInWords,
  allowedNames,
  dayInWords,
  keepsInWords,
  moreInLargerPlans,
  PLAN_WORDS,
  planName,
} from '@/Components/Communities/plan-words';
import { PlanChoices } from '@/Components/Communities/PlanChoices';
import { PlanLimits } from '@/Components/Communities/PlanLimits';
import type { BreadcrumbItem } from '@/Components/ui';
import { buttonClasses, Callout, Card, CardBody, CardHeader, cn, PageHeading } from '@/Components/ui';

/**
 * WARNING: aligned with CommunityPlanController.php
 */
export interface CommunityPlanPageProps {
  community: Community;
  plan: CommunityPlan;
  /**
   * The owner asks for another plan. An admin reads who can
   */
  isOwner: boolean;
}

/**
 * "Plan" (#1910), for the owner and the admins: what the community has and why, how much it uses, and what the other plans have
 */
export default function CommunityPlanPage({ community, plan, isOwner }: CommunityPlanPageProps) {
  const contactEmail = useTypedPage().props.instance?.contactEmail ?? '';
  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: 'Settings', href: route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug }), icon: <FaGear /> },
    { label: PLAN_WORDS.title },
  ];
  // The first plan says it in its own sentence, and a plan without a known reason says nothing about its days
  const lastDay = plan.reason === null ? null : plan.ends_on === null ? PLAN_WORDS.noLastDay : PLAN_WORDS.lastDay(plan.ends_on);

  return (
    <AppLayout
      contentWidth="form"
      browserPageTitle={`${community.name} - ${PLAN_WORDS.title}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <PageHeading className="mb-6">{PLAN_WORDS.title}</PageHeading>
      <div className="flex flex-col gap-6">
        <Card aria-labelledby="yours-title">
          <CardHeader title={<span id="yours-title">{PLAN_WORDS.yours}</span>} />
          <CardBody className="flex flex-col gap-4">
            <div className="flex flex-col gap-1 wrap-anywhere">
              <p className="text-2xl font-extrabold">{plan.plan === null ? PLAN_WORDS.noPlan : planName(plan.plan)}</p>
              <p>
                {PLAN_WORDS.source[plan.source ?? 'none']} {lastDay}
              </p>
              {plan.reason !== null && (
                <p className="text-sm text-muted">
                  Why: <bdi>{plan.reason}</bdi>
                </p>
              )}
            </div>
            {plan.plan !== null && plan.kept_plan !== null && (
              <Callout title={PLAN_WORDS.keepsTitle}>{keepsInWords(plan.plan, plan.kept_plan)}</Callout>
            )}
          </CardBody>
        </Card>

        <Card aria-labelledby="use-title">
          <CardHeader title={<span id="use-title">In use</span>} />
          <CardBody>
            <PlanLimits plan={plan} communitySlug={community.slug} isOwner={isOwner} />
          </CardBody>
        </Card>

        <Card aria-labelledby="has-title">
          <CardHeader title={<span id="has-title">What you can use</span>} />
          <CardBody>
            <ul className="flex flex-col gap-2">
              {allowedNames(plan).map((name) => (
                <li key={name} className="flex items-start gap-3">
                  <FaCheck aria-hidden="true" className="mt-1 size-4 shrink-0 text-success" />
                  <span className="min-w-0">{name}</span>
                </li>
              ))}
            </ul>
            {moreInLargerPlans(plan).map((sentence) => (
              <p key={sentence} className="mt-4 text-sm wrap-anywhere text-muted">
                {sentence}
              </p>
            ))}
          </CardBody>
        </Card>

        <Card aria-labelledby="plans-title">
          <CardHeader title={<span id="plans-title">The plans of this site</span>} />
          <CardBody className="flex flex-col gap-4">
            <PlanChoices plans={plan.plans} current={plan.plan?.key ?? null} />
            <div className="flex flex-wrap items-center gap-x-4 gap-y-3">
              <p className="min-w-0 grow text-sm">{isOwner ? PLAN_WORDS.change : PLAN_WORDS.askTheOwner}</p>
              {isOwner && contactEmail !== '' && (
                <a
                  href={`mailto:${contactEmail}?subject=${encodeURIComponent(`The plan of ${community.name}`)}`}
                  className={cn(buttonClasses({ variant: 'secondary' }), 'h-auto min-h-11 max-w-full py-2 whitespace-normal md:min-h-10')}
                >
                  {PLAN_WORDS.write}
                </a>
              )}
            </div>
          </CardBody>
        </Card>

        {plan.acts.length > 0 && (
          <Card aria-labelledby="acts-title">
            {/* On a narrow screen, this title needs two lines */}
            <CardHeader
              title={
                <span id="acts-title" className="whitespace-normal">
                  What the team of this site did
                </span>
              }
            />
            <CardBody>
              <ul className="flex flex-col gap-4">
                {plan.acts.map((act, index) => (
                  <li key={plan.acts.length - index} className="flex flex-col gap-1 wrap-anywhere">
                    <span className="font-bold">{actInWords(act)}</span>
                    <span className="text-sm text-muted">
                      {dayInWords(act.on)}
                      {act.reason !== null && (
                        <>
                          . Why: <bdi>{act.reason}</bdi>
                        </>
                      )}
                    </span>
                  </li>
                ))}
              </ul>
            </CardBody>
          </Card>
        )}
      </div>
    </AppLayout>
  );
}
