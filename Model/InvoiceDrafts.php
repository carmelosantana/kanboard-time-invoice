<?php

namespace Kanboard\Plugin\TimeInvoice\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

/**
 * What the invoice pages and the MCP tools share: who may read and write a project's invoices,
 * the defaults a new draft starts from, its limits, and the snapshot its totals come from.
 */
class InvoiceDrafts extends Base
{
    public const GROUPS = ['task', 'day', 'week', 'total'];

    private const MAX_RATE = 1000000000;

    /** Defensive dependency gate — TimeReport supplies the hours source. */
    public function hasTimeReport(): bool
    {
        return isset($this->container['timeReportModel']);
    }

    /** @return list<int> active projects the user belongs to; administrators get no extra ones */
    public function accessibleProjectIds(int $userId): array
    {
        return array_map('intval', $this->projectPermissionModel->getActiveProjectIds($userId));
    }

    /**
     * Writing invoices (save, issue, mark paid, delete) changes what a client is
     * billed, so a read-only project viewer may look but not touch.
     */
    public function canWriteInvoices(int $projectId, int $userId): bool
    {
        if (! in_array($projectId, $this->accessibleProjectIds($userId), true)) {
            return false;
        }
        if ($this->userSession->isAdmin()) {
            return true;
        }
        $role = (string) $this->projectUserRoleModel->getUserRole($projectId, $userId);
        return $role !== '' && $role !== Role::PROJECT_VIEWER;
    }

    /**
     * TimeInvoice bills only one person's hours: report() is called with six
     * positional arguments, so its $subjectUserIds/$allUsers default to
     * self-only. Until the "Bill hours for" control ships, warn rather than
     * under-bill silently.
     *
     * A non-manager cannot see other people's hours (TimeReport gates this), so
     * they get a generic warning — and only on a genuinely multi-person project,
     * otherwise the banner would be permanently on.
     *
     * @param ?int $billedUserId whose hours are billed; the requesting user by default
     * @return array{visible:bool,specific:bool,people:int,hours:float}
     */
    public function unbilledParticipants(int $projectId, string $start, string $end, int $userId, ?int $billedUserId = null): array
    {
        $silent = ['visible' => false, 'specific' => false, 'people' => 0, 'hours' => 0.0];

        if (! $this->hasTimeReport()) {
            return $silent;
        }
        $model = $this->timeReportModel;
        if (! method_exists($model, 'participants') || ! method_exists($model, 'canReportOnOthers')) {
            return $silent;
        }

        try {
            if (! $model->canReportOnOthers($projectId, $userId)) {
                $members = $this->projectUserRoleModel->getAssignableUsers($projectId);
                return count($members) > 1
                    ? ['visible' => true, 'specific' => false, 'people' => 0, 'hours' => 0.0]
                    : $silent;
            }

            $all = $model->participants($projectId, $start, $end, $userId);
        } catch (\Throwable $e) {
            return $silent;
        }

        unset($all[$billedUserId ?? $userId]);
        if ($all === []) {
            return $silent;
        }

        return [
            'visible'  => true,
            'specific' => true,
            'people'   => count($all),
            'hours'    => round((float) array_sum(array_column($all, 'hours')), 2),
        ];
    }

    public function globalDefaults(): array
    {
        $cfg = $this->configModel;
        return [
            'business'    => json_decode($cfg->get('timeinvoice_business', '{}'), true) ?: [],
            'currency'    => json_decode($cfg->get('timeinvoice_currency', '{"code":"USD","symbol":"$"}'), true) ?: ['code' => 'USD', 'symbol' => '$'],
            'rate'        => (float) $cfg->get('timeinvoice_rate', '0'),
            'tax_enabled' => $cfg->get('timeinvoice_tax_enabled', '0') === '1',
            'tax_rate'    => (float) $cfg->get('timeinvoice_tax_rate', '0'),
            'terms'       => $cfg->get('timeinvoice_terms', ''),
            'terms_days'  => (int) $cfg->get('timeinvoice_terms_days', '30'),
        ];
    }

    public function projectDefaults(int $projectId): array
    {
        return (new ProjectSettingsModel($this->container))->get($projectId);
    }

    /** What the invoice form starts from: global, then project, then the stored draft. */
    public function prefill(int $projectId, array $existing = []): array
    {
        return DefaultsResolver::resolve($this->globalDefaults(), $this->projectDefaults($projectId), $existing);
    }

    /** The posted form as a draft. Call validate() before using it. */
    public function fromForm(array $v): array
    {
        return [
            'range'       => ['start' => trim((string) ($v['start_date'] ?? '')), 'end' => trim((string) ($v['end_date'] ?? ''))],
            'granularity' => in_array($v['granularity'] ?? '', self::GROUPS, true) ? $v['granularity'] : 'task',
            'rate'        => (float) ($v['rate'] ?? 0),
            'tax_enabled' => ! empty($v['tax_enabled']),
            'tax_rate'    => (float) ($v['tax_rate'] ?? 0),
            'client'      => ['name' => $v['client_name'] ?? '', 'address' => $v['client_address'] ?? '', 'email' => $v['client_email'] ?? ''],
            'terms'       => (string) ($v['terms'] ?? ''),
            'terms_days'  => (int) ($v['terms_days'] ?? 30),
            'notes'       => (string) ($v['notes'] ?? ''),
        ];
    }

    /** @throws InvalidArgumentException with a message for the person or agent who sent the draft */
    public function validate(array $draft): void
    {
        $start = $draft['range']['start'] ?? '';
        $end   = $draft['range']['end'] ?? '';
        if (! self::isDate($start) || ! self::isDate($end) || $start > $end) {
            throw new InvalidArgumentException(t('The start and end dates must be real dates as YYYY-MM-DD, with the start date first.'));
        }
        if (! in_array($draft['granularity'] ?? 'task', self::GROUPS, true)) {
            throw new InvalidArgumentException(t('Line items are grouped by task, day, week or total.'));
        }

        $rate = (float) ($draft['rate'] ?? 0);
        if (! ($rate >= 0 && $rate <= self::MAX_RATE)) {
            throw new InvalidArgumentException(t('The hourly rate must be 0 or more.'));
        }
        $tax = (float) ($draft['tax_rate'] ?? 0);
        if (! ($tax >= 0 && $tax <= 100)) {
            throw new InvalidArgumentException(t('The tax rate must be from 0 to 100 percent.'));
        }
        $days = (int) ($draft['terms_days'] ?? 0);
        if ($days < 0 || $days > 365) {
            throw new InvalidArgumentException(t('The payment terms must be from 0 to 365 days.'));
        }

        $client = $draft['client'] ?? [];
        foreach ([
            [t('client name'), $client['name'] ?? '', 200],
            [t('client address'), $client['address'] ?? '', 1000],
            [t('client email'), $client['email'] ?? '', 254],
            [t('notes'), $draft['notes'] ?? '', 5000],
        ] as [$field, $text, $max]) {
            if (mb_strlen((string) $text) > $max) {
                throw new InvalidArgumentException(t('The %s can have at most %d characters.', $field, $max));
            }
        }
    }

    /** True for a real calendar date written YYYY-MM-DD. */
    private static function isDate(mixed $value): bool
    {
        $date = is_string($value) ? \DateTime::createFromFormat('!Y-m-d', $value) : false;

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Assemble the immutable snapshot frozen onto an issued invoice.
     *
     * Currency is project-level only (global < project): billing one client in
     * two currencies is not a real scenario, and the form does not offer it.
     * terms_days layers global < project < draft, because a rush Net-15 on a
     * single invoice IS a real scenario.
     */
    public function snapshot(array $draft, int $userId): array
    {
        $projectId = (int) $draft['project_id'];
        $issueDate = $draft['issue_date'] ?? date('Y-m-d');
        $rate      = (float) ($draft['rate'] ?? 0);

        $global  = $this->globalDefaults();
        $project = $this->projectDefaults($projectId);
        $currency  = $project['currency'] ?? ($global['currency'] ?? ['code' => 'USD', 'symbol' => '$']);
        $termsDays = (int) ($draft['terms_days']
            ?? $project['terms_days']
            ?? $global['terms_days']
            ?? 30);

        // Bill the draft owner's hours; a request-built preview has no owner yet.
        // No completed-task detail: only the breakdown is billed.
        $billedUserId = (int) ($draft['user_id'] ?? $userId);
        $report = $this->timeReportModel->report(
            $projectId,
            $draft['range']['start'], $draft['range']['end'],
            $draft['granularity'] ?? 'task', false, $billedUserId
        );
        $items  = InvoiceBuilder::lineItems($report['breakdown'] ?? [], $rate);
        $totals = InvoiceBuilder::totals($items, ! empty($draft['tax_enabled']), (float) ($draft['tax_rate'] ?? 0));

        return [
            'issue_date' => $issueDate,
            'due_date'   => date('Y-m-d', strtotime($issueDate . ' +' . $termsDays . ' days')),
            'range'      => $draft['range'],
            'granularity'=> $draft['granularity'] ?? 'task',
            'currency'   => $currency,
            'business'   => $global['business'] ?? [],
            'client'     => $draft['client'] ?? [],
            'rate'       => $rate,
            'line_items' => $items,
            'subtotal'   => $totals['subtotal'],
            'tax'        => ['enabled' => ! empty($draft['tax_enabled']), 'rate' => (float) ($draft['tax_rate'] ?? 0), 'amount' => $totals['tax']],
            'total'      => $totals['total'],
            'notes'      => (string) (! empty($draft['notes']) ? $draft['notes'] : ($global['terms'] ?? '')),
        ];
    }

    /** Draft -> live snapshot (status draft, dated today); issued/paid -> the stored frozen snapshot. */
    public function snapshotOf(array $record, int $userId): array
    {
        if (($record['status'] ?? '') !== 'draft') {
            return $record;
        }
        $record['issue_date'] = date('Y-m-d');

        return ['status' => 'draft', 'number' => null] + $this->snapshot($record, $userId);
    }

    /**
     * Condense a snapshot into the numbers the draft form shows live.
     *
     * @return array{hours:float,line_count:int,subtotal:float,tax:float,total:float,symbol:string}
     */
    public static function totals(array $snapshot): array
    {
        $items = $snapshot['line_items'] ?? [];
        return [
            'hours'      => round((float) array_sum(array_column($items, 'hours')), 2),
            'line_count' => count($items),
            'subtotal'   => (float) ($snapshot['subtotal'] ?? 0.0),
            'tax'        => (float) ($snapshot['tax']['amount'] ?? 0.0),
            'total'      => (float) ($snapshot['total'] ?? 0.0),
            'symbol'     => (string) ($snapshot['currency']['symbol'] ?? '$'),
        ];
    }
}
