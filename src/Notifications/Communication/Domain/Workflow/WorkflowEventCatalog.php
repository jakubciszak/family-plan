<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Workflow;

/** Public workflow trigger identifiers, not internal event class names or proof of live delivery. */
final class WorkflowEventCatalog
{
    private const GROUPS = [
        'tasks' => [
            'task_execution.completed',
            'task_execution.taken',
            'task_execution.assigned',
            'task_execution.booked',
            'task_execution.approved',
            'task_execution.rejected',
            'task_execution.abandoned',
            'task_execution.rescheduled',
            'task_execution.deleted',
            'task.created',
            'task.unassigned',
            'task_template.created',
            'task_template.updated',
            'task_template.activated',
            'task_template.deactivated',
            'task_template.deleted',
        ],
        'points' => [
            'points.awarded',
            'points.deducted',
            'points.bonus_revoked',
            'points.wallet_created',
            'bonus_rule.created',
            'bonus_rule.updated',
            'bonus_rule.activated',
            'bonus_rule.deactivated',
        ],
        'money' => [
            'allowance.income_recorded',
            'allowance.expense_recorded',
            'allowance.payout_offered',
            'allowance.payout_confirmed',
            'allowance.payout_cancelled',
            'allowance.week_closed',
            'allowance.week_reopened',
            'allowance.rule_set',
            'allowance.rule_removed',
            'savings_goal.created',
            'savings_goal.updated',
            'savings_goal.deposit',
            'savings_goal.withdrawal',
            'savings_goal.spent',
            'savings_goal.closed',
        ],
        'planning' => [
            'action_plan.created',
            'action_plan.updated',
            'action_plan.deleted',
            'calendar_event.created',
            'calendar_event.updated',
            'calendar_event.cancelled',
            'calendar_event.occurrence_changed',
            'calendar_event.occurrence_restored',
            'calendar_event.participation_changed',
            'calendar_tag.created',
            'calendar_tag.updated',
            'calendar_tag.archived',
            'school_timetable.imported',
            'school_timetable.student_linked',
        ],
        'people' => [
            'team.created',
            'team.updated',
            'team.member_invited',
            'team.invitation_accepted',
            'team.member_removed',
            'user.created',
            'user.registered',
            'user.activated',
            'user.logged_in',
            'user.logged_out',
            'user.password_changed',
            'user.phone_updated',
        ],
        'communication' => [
            'notification.preferences_changed',
            'notification.policy_updated',
            'notification.read',
            'sms.reminder_changed',
            'sms.guardian_requirement_changed',
            'workflow.published',
            'workflow.paused',
        ],
        'rules' => [
            'status_rule.created',
            'status_rule.updated',
            'status_rule.activated',
            'status_rule.deactivated',
        ],
    ];

    /** @return array<string, list<string>> */
    public static function groups(): array
    {
        return self::GROUPS;
    }

    /** @return list<string> */
    public static function events(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    /** @return list<string> Events with a real, transactionally scoped source. */
    public static function liveEvents(): array
    {
        return [
            'points.awarded',
            'points.deducted',
            'points.bonus_revoked',
            'points.wallet_created',
            'bonus_rule.created',
            'bonus_rule.updated',
            'bonus_rule.activated',
            'bonus_rule.deactivated',
            'allowance.payout_offered',
            'allowance.payout_confirmed',
            'allowance.payout_cancelled',
            'allowance.week_closed',
            'allowance.week_reopened',
            'allowance.rule_set',
            'allowance.rule_removed',
            'team.updated',
            'team.member_invited',
            'team.invitation_accepted',
            'team.member_removed',
            'user.activated',
            'user.logged_in',
            'user.logged_out',
            'user.password_changed',
            'user.phone_updated',
            'notification.preferences_changed',
            'notification.read',
            'sms.reminder_changed',
            'sms.guardian_requirement_changed',
            'workflow.published',
            'workflow.paused',
            'status_rule.created',
            'status_rule.updated',
            'status_rule.activated',
            'status_rule.deactivated',
            'task_execution.completed',
            'task_execution.taken',
            'task_execution.assigned',
            'task_execution.booked',
            'task_execution.approved',
            'task_execution.rejected',
            'task_execution.abandoned',
            'task_execution.rescheduled',
            'task_execution.deleted',
            'task.created',
            'task.unassigned',
            'task_template.created',
            'task_template.updated',
            'task_template.activated',
            'task_template.deactivated',
            'task_template.deleted',
            'action_plan.created',
            'action_plan.updated',
            'action_plan.deleted',
            'calendar_event.created',
            'calendar_event.updated',
            'calendar_event.cancelled',
            'calendar_event.occurrence_changed',
            'calendar_event.occurrence_restored',
            'calendar_event.participation_changed',
            'calendar_tag.created',
            'calendar_tag.updated',
            'calendar_tag.archived',
            'school_timetable.imported',
            'school_timetable.student_linked',
            'allowance.income_recorded',
            'allowance.expense_recorded',
            'savings_goal.created',
            'savings_goal.updated',
            'savings_goal.deposit',
            'savings_goal.withdrawal',
            'savings_goal.spent',
            'savings_goal.closed',
            'team.created',
            'user.created',
            'user.registered',
            'notification.policy_updated',
        ];
    }

    public static function isLive(string $id): bool
    {
        return in_array($id, self::liveEvents(), true);
    }

    public static function contains(mixed $id): bool
    {
        return is_string($id) && in_array($id, self::events(), true);
    }
}
