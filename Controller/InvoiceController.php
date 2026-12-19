<?php

namespace Kanboard\Plugin\TimeInvoice\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\TimeInvoice\Model\CoverNoteRefused;
use Kanboard\Plugin\TimeInvoice\Model\InvoiceDrafts;

class InvoiceController extends BaseController
{
    /** The rules and numbers the pages share with the MCP tools. */
    private function drafts(): InvoiceDrafts
    {
        return new InvoiceDrafts($this->container);
    }

    protected function hasTimeReport(): bool
    {
        return $this->drafts()->hasTimeReport();
    }

    protected function accessibleProjectIds(int $userId): array
    {
        return $this->drafts()->accessibleProjectIds($userId);
    }

    protected function canWriteInvoices(int $projectId, int $userId): bool
    {
        return $this->drafts()->canWriteInvoices($projectId, $userId);
    }

    /**
     * The picker's options, derived from the SAME id list the access guard uses,
     * so the dropdown can never offer a project that form()/project() will reject.
     * One hashtable query rather than N getById() calls.
     *
     * @return array<int,string> project_id => name, sorted by name
     */
    protected function accessibleProjects(int $userId): array
    {
        $ids = $this->accessibleProjectIds($userId);
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->hashtable(\Kanboard\Model\ProjectModel::TABLE)
            ->in('id', $ids)
            ->getAll('id', 'name');
        asort($rows);
        return $rows;
    }

    protected function unbilledParticipants(int $projectId, string $start, string $end, int $userId): array
    {
        return $this->drafts()->unbilledParticipants($projectId, $start, $end, $userId);
    }

    protected function aiRegistry(): ?object
    {
        $cls = '\\Kanboard\\Plugin\\AiConnector\\Model\\ProviderRegistry';
        return class_exists($cls) ? new $cls($this->container) : null;
    }

    protected function aiCatalog(): ?object
    {
        $cls = '\\Kanboard\\Plugin\\AiConnector\\Model\\ModelCatalog';
        return class_exists($cls) ? new $cls($this->container) : null;
    }

    /** AiQuota is AiConnector's shared spend guard (1.3.0+); without it the cover note stays off. */
    protected function aiQuota(): ?object
    {
        $cls = '\\Kanboard\\Plugin\\AiConnector\\Model\\AiQuota';
        return class_exists($cls) ? new $cls($this->container) : null;
    }

    /** The three AiConnector classes must exist, the routing API (1.4.0+) must be there AND a provider must be usable. */
    protected function aiReady(): bool
    {
        $reg = $this->aiRegistry();
        return method_exists('\\Kanboard\\Plugin\\AiConnector\\Model\\ProviderRegistry', 'resolve')
            && $reg !== null && $this->aiCatalog() !== null && $this->aiQuota() !== null && $reg->isReady();
    }

    /** The shared picker's options for the cover-note feature in this project; hidden when AI is not ready. */
    protected function aiOptions(int $projectId): array
    {
        $reg = $this->aiReady() ? $this->aiRegistry() : null;
        return $reg !== null
            ? $reg->pickerOptions('timeinvoice.cover_note', $projectId)
            : ['show' => false, 'profiles' => [], 'selected' => ''];
    }

    /** Cross-project invoice list + outstanding total. */
    public function list(): void
    {
        if (! $this->hasTimeReport()) {
            $this->response->html($this->helper->layout->app('TimeInvoice:invoice/list', [
                'title' => t('Invoices'), 'missing_dependency' => true,
                'invoices' => [], 'outstanding' => [], 'project' => null, 'projects' => [],
                'currency' => array('code' => 'USD', 'symbol' => '$'),
            ]));
            return;
        }
        $userId = $this->userSession->getId();
        $pids = $this->accessibleProjectIds($userId);
        $this->response->html($this->helper->layout->app('TimeInvoice:invoice/list', [
            'title'       => t('Invoices'),
            'invoices'    => $this->invoiceModel->listAll($pids),
            'outstanding' => $this->invoiceModel->outstandingByCurrency($pids),
            'project'     => null,
            'projects'    => $this->accessibleProjects($userId),
            'missing_dependency' => false,
            'currency'    => $this->globalDefaults()['currency'] ?? array('code' => 'USD', 'symbol' => '$'),
        ]));
    }

    /** Per-project invoice list. */
    public function project(): void
    {
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        if (! in_array($projectId, $this->accessibleProjectIds($userId), true)) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'list', ['plugin' => 'TimeInvoice']));
            return;
        }
        $this->response->html($this->helper->layout->app('TimeInvoice:invoice/list', [
            'title'       => t('Invoices'),
            'invoices'    => $this->invoiceModel->listByProject($projectId),
            'outstanding' => $this->invoiceModel->outstandingByCurrency([$projectId]),
            'project'     => $this->projectModel->getById($projectId),
            'projects'    => [],
            'missing_dependency' => ! $this->hasTimeReport(),
            'currency'    => $this->globalDefaults()['currency'] ?? array('code' => 'USD', 'symbol' => '$'),
        ]));
    }

    /** Invoice detail page — the home for every per-invoice action. */
    public function show(): void
    {
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        $id = $this->request->getStringParam('id');

        if (! in_array($projectId, $this->accessibleProjectIds($userId), true) || ! $this->hasTimeReport()) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'list', ['plugin' => 'TimeInvoice']));
            return;
        }

        $snap = $this->snapshotForPdf($projectId, $id, $userId);
        if ($snap === []) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
            return;
        }

        $record = $this->invoiceModel->load($projectId, $id);
        $this->response->html($this->helper->layout->app('TimeInvoice:invoice/show', [
            'title'      => t('Invoice'),
            'project'    => $this->projectModel->getById($projectId),
            'invoice'    => $snap,
            'status'     => (string) ($record['status'] ?? 'draft'),
            'invoice_id' => $id,
            'unbilled'   => $this->unbilledParticipants(
                $projectId,
                (string) ($snap['range']['start'] ?? date('Y-m-01')),
                (string) ($snap['range']['end'] ?? date('Y-m-d')),
                $userId
            ),
        ]));
    }

    protected function globalDefaults(): array
    {
        return $this->drafts()->globalDefaults();
    }

    protected function projectDefaults(int $projectId): array
    {
        return $this->drafts()->projectDefaults($projectId);
    }

    public function form(): void
    {
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        if (! in_array($projectId, $this->accessibleProjectIds($userId), true)) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'list', ['plugin' => 'TimeInvoice']));
            return;
        }

        $id = $this->request->getStringParam('id');
        $existing = $id !== '' ? $this->invoiceModel->load($projectId, $id) : null;
        if (! \Kanboard\Plugin\TimeInvoice\Model\InvoiceModel::isEditable($existing)) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'show', ['plugin' => 'TimeInvoice', 'project_id' => $projectId, 'id' => $id]));
            return;
        }

        $this->renderForm($projectId, $userId, array_merge([
            'project_id'  => $projectId,
            'id'          => $id,
            'start_date'  => $existing['range']['start'] ?? date('Y-m-01'),
            'end_date'    => $existing['range']['end'] ?? date('Y-m-d'),
            'granularity' => $existing['granularity'] ?? 'task',
        ], $this->drafts()->prefill($projectId, $existing ?? [])));
    }

    private function renderForm(int $projectId, int $userId, array $values): void
    {
        $this->response->html($this->helper->layout->app('TimeInvoice:invoice/form', [
            'title'              => t('New invoice'),
            'project'            => $this->projectModel->getById($projectId),
            'values'             => $values,
            'ai_ready'           => $this->aiReady(),
            'ai_options'         => $this->aiOptions($projectId),
            'unbilled'           => $this->unbilledParticipants(
                $projectId,
                (string) $values['start_date'],
                (string) $values['end_date'],
                $userId
            ),
        ]));
    }

    protected function buildDraftFromRequest(array $v): array
    {
        return $this->drafts()->fromForm($v);
    }

    public function saveDraft(): void
    {
        $this->checkCSRFForm();
        $userId = $this->userSession->getId();
        $v = $this->request->getValues();
        $projectId = (int) ($v['project_id'] ?? 0);
        if (! $this->canWriteInvoices($projectId, $userId)) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'list', ['plugin' => 'TimeInvoice']));
            return;
        }

        $draft = $this->buildDraftFromRequest($v);
        $id = (string) ($v['id'] ?? '');
        $existing = $id !== '' ? $this->invoiceModel->load($projectId, $id) : null;
        if (! \Kanboard\Plugin\TimeInvoice\Model\InvoiceModel::isEditable($existing)) {
            $this->flash->failure(t('Only draft invoices can be edited.'));
            $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
            return;
        }

        try {
            $this->drafts()->validate($draft);
        } catch (\InvalidArgumentException $e) {
            // Show the form again as it was typed; nothing was saved.
            $this->flash->failure($e->getMessage());
            $this->renderForm($projectId, $userId, array_merge($v, $draft, [
                'project_id' => $projectId, 'id' => $id, 'start_date' => $draft['range']['start'], 'end_date' => $draft['range']['end'],
            ]));
            return;
        }

        if ($existing !== null) {
            $this->invoiceModel->createDraft($projectId, $userId, array_merge($draft, ['id' => $existing['id']]));
        } else {
            $this->invoiceModel->createDraft($projectId, $userId, $draft);
        }
        $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
    }

    private function validDate(string $value, string $fallback): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : $fallback;
    }

    protected function freezeSnapshot(array $draft, int $userId): array
    {
        return $this->drafts()->snapshot($draft, $userId);
    }

    protected function totalsPayload(array $snapshot): array
    {
        return InvoiceDrafts::totals($snapshot);
    }

    /**
     * POST — live totals for the draft form. Mirrors generateCoverNote()'s seam:
     * the form AJAXes $form.serialize(), so project_id arrives in the BODY.
     */
    public function previewTotals(): void
    {
        $this->checkCSRFForm();
        $userId = $this->userSession->getId();
        // getValues() is single-use/stateful — read it ONCE.
        $values = $this->request->getValues();
        $projectId = $this->requestProjectId($values);

        if (! in_array($projectId, $this->accessibleProjectIds($userId), true) || ! $this->hasTimeReport()) {
            $this->response->json(['error' => t('Not available for this project.')], 400);
            return;
        }

        $draft = array_merge($this->buildDraftFromRequest($values), ['project_id' => $projectId]);
        try {
            $this->drafts()->validate($draft);
        } catch (\InvalidArgumentException $e) {
            $this->response->json(['error' => $e->getMessage()], 400);
            return;
        }
        $this->response->json($this->totalsPayload($this->freezeSnapshot($draft, $userId)));
    }

    public function send(): void
    {
        $this->checkCSRFParam();
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        $id = $this->request->getStringParam('id');
        if (! $this->canWriteInvoices($projectId, $userId) || ! $this->hasTimeReport()) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'list', ['plugin' => 'TimeInvoice']));
            return;
        }
        $draft = $this->invoiceModel->load($projectId, $id);
        if ($draft !== null && ($draft['status'] ?? '') === 'draft') {
            $draft['issue_date'] = date('Y-m-d');
            $snapshot = $this->freezeSnapshot($draft, $userId);
            $this->invoiceModel->send($projectId, $id, $snapshot);
        }
        $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
    }

    public function markPaid(): void
    {
        $this->checkCSRFParam();
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        if ($this->canWriteInvoices($projectId, $userId)) {
            $this->invoiceModel->markPaid($projectId, $this->request->getStringParam('id'));
        }
        $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
    }

    /** Draft -> live preview snapshot (status draft); sent/paid -> stored frozen snapshot. */
    protected function snapshotForPdf(int $projectId, string $id, int $userId): array
    {
        $record = $this->invoiceModel->load($projectId, $id);

        return $record === null ? [] : $this->drafts()->snapshotOf($record, $userId);
    }

    /**
     * Headers for the PDF response. Download and View have to differ on the
     * wire or they are the same button: Content-Disposition alone loses to a
     * browser configured to download PDFs, so Download also sends
     * octet-stream, which nothing renders, while View sends the real PDF type
     * so the built-in viewer takes it. (A browser set to always download PDFs
     * will still download View — that is a client preference no server header
     * can override.)
     *
     * Pure seam so the choice is unit-testable without HTTP.
     *
     * @return array<string,string>
     */
    protected function pdfHeaders(bool $inline, string $name): array
    {
        if ($inline) {
            return [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $name . '"',
            ];
        }

        return [
            'Content-Type'              => 'application/octet-stream',
            'Content-Disposition'       => 'attachment; filename="' . $name . '"',
            'Content-Transfer-Encoding' => 'binary',
        ];
    }

    public function pdf(): void
    {
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        $id = $this->request->getStringParam('id');
        if (! in_array($projectId, $this->accessibleProjectIds($userId), true) || ! $this->hasTimeReport()) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'list', ['plugin' => 'TimeInvoice']));
            return;
        }
        $snap = $this->snapshotForPdf($projectId, $id, $userId);
        if ($snap === []) {
            $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
            return;
        }
        $bytes = $this->invoicePdf->render($snap);
        $name = ($snap['number'] ?? 'draft') . '.pdf';

        $inline = $this->request->getIntegerParam('inline') === 1;

        $this->response->withoutCache();
        foreach ($this->pdfHeaders($inline, $name) as $header => $value) {
            $this->response->withHeader($header, $value);
        }
        $this->response->withBody($bytes);
        $this->response->send();
    }

    /** Map request values → the CoverNoteGenerator context. Pure enough to unit-test. */
    protected function coverNoteContext(array $v, int $projectId, int $userId): array
    {
        return [
            'project_id'   => $projectId,
            'user_id'      => $userId,
            'start'        => $this->validDate($v['start_date'] ?? '', date('Y-m-01')),
            'end'          => $this->validDate($v['end_date'] ?? '', date('Y-m-d')),
            'granularity'  => in_array($v['granularity'] ?? '', ['day', 'week', 'task', 'total'], true) ? $v['granularity'] : 'task',
            'rate'         => (float) ($v['rate'] ?? 0),
            'tax_enabled'  => ! empty($v['tax_enabled']),
            'tax_rate'     => (float) ($v['tax_rate'] ?? 0),
            'project_name' => (string) ($this->projectModel->getById($projectId)['name'] ?? ''),
            'client'       => ['name' => (string) ($v['client_name'] ?? '')],
            'currency'     => $this->globalDefaults()['currency'] ?? ['code' => 'USD', 'symbol' => '$'],
            'style'        => (string) $this->configModel->get('timeinvoice_ai_style', ''),
        ];
    }

    /**
     * Resolve project_id from the POST body ($_POST), not the query string.
     * The invoice form AJAXes it as a hidden field via $form.serialize(), so
     * getIntegerParam() ($_GET) would see 0 — read it from getValues() instead.
     */
    protected function requestProjectId(array $values): int
    {
        return (int) ($values['project_id'] ?? 0);
    }

    /** POST — generate an AI cover note as JSON for the draft form. */
    public function generateCoverNote(): void
    {
        $this->checkCSRFForm();
        $userId = $this->userSession->getId();
        $values = $this->request->getValues();
        $projectId = $this->requestProjectId($values);

        // A stored invoice belongs to its own project: a posted project_id that disagrees is a forgery.
        $invoiceId = (string) ($values['id'] ?? '');
        $storedProject = $invoiceId !== '' ? $this->invoiceModel->projectIdOf($invoiceId) : null;
        if ($storedProject !== null && $storedProject !== $projectId) {
            $this->response->json(['error' => t('Not available for this project.')], 400);
            return;
        }

        // Drafting a cover note is invoice writing, and it spends the provider's credit: viewers may not.
        if (! $this->canWriteInvoices($projectId, $userId) || ! $this->hasTimeReport()) {
            $this->response->json(['error' => t('Not available for this project.')], 400);
            return;
        }
        if (! $this->aiReady()) {
            $this->response->json(['error' => t('AI cover notes need the AiConnector plugin (1.4.0+) with a configured provider.')], 400);
            return;
        }

        // The posted pick is only a request: resolve() decides which profile runs for this project.
        $pick = (string) ($values['ai_profile'] ?? '');
        $profile = (string) $this->aiRegistry()->resolve('timeinvoice.cover_note', $projectId, $pick !== '' ? $pick : null);
        if ($profile === '') {
            $this->response->json(['error' => t('AI cover notes need the AiConnector plugin (1.4.0+) with a configured provider.')], 400);
            return;
        }

        $ctx = $this->coverNoteContext($values, $projectId, $userId);
        $ctx['profile_id'] = $profile;
        try {
            $note = $this->coverNoteGenerator->generate($ctx, $this->aiRegistry(), $this->aiCatalog(), $this->aiQuota());
        } catch (CoverNoteRefused $e) {
            $this->response->json(['error' => $e->getMessage()], 429);
            return;
        }

        if ($note === null) {
            $this->response->json(['error' => t('The model returned no cover note. Try again or pick a different provider.')], 502);
            return;
        }
        $this->response->json(['note' => $note]);
    }

    public function delete(): void
    {
        $this->checkCSRFParam();
        $userId = $this->userSession->getId();
        $projectId = $this->request->getIntegerParam('project_id');
        if ($this->canWriteInvoices($projectId, $userId)) {
            $this->invoiceModel->delete($projectId, $this->request->getStringParam('id'));
        }
        $this->response->redirect($this->helper->url->to('InvoiceController', 'project', ['plugin' => 'TimeInvoice', 'project_id' => $projectId]));
    }
}
