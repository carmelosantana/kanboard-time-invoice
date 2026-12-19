<?php

namespace Kanboard\Plugin\TimeInvoice;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\TimeInvoice\Model\McpInvoices;

class Plugin extends Base
{
    public function initialize(): void
    {
        $this->container['invoiceModel'] = fn ($c) => new \Kanboard\Plugin\TimeInvoice\Model\InvoiceModel($c);
        $this->container['invoicePdf']   = fn ($c) => new \Kanboard\Plugin\TimeInvoice\Model\InvoicePdf($c);
        $this->container['invoiceProjectSettingsModel'] = fn ($c) => new \Kanboard\Plugin\TimeInvoice\Model\ProjectSettingsModel($c);
        $this->container['coverNoteGenerator'] = fn ($c) => new \Kanboard\Plugin\TimeInvoice\Model\CoverNoteGenerator($c);

        $this->helper->register('invoice', \Kanboard\Plugin\TimeInvoice\Helper\InvoiceHelper::class);

        // Routes (clean-URL ids).
        $this->route->addRoute('timeinvoice', 'InvoiceController', 'list', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/project', 'InvoiceController', 'project', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/form', 'InvoiceController', 'form', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/show', 'InvoiceController', 'show', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/save', 'InvoiceController', 'saveDraft', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/send', 'InvoiceController', 'send', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/paid', 'InvoiceController', 'markPaid', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/delete', 'InvoiceController', 'delete', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/pdf', 'InvoiceController', 'pdf', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/preview-totals', 'InvoiceController', 'previewTotals', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/generate-note', 'InvoiceController', 'generateCoverNote', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/project/settings', 'ProjectSettingsController', 'show', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/project/settings/save', 'ProjectSettingsController', 'save', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/settings', 'TimeInvoiceSettingsController', 'show', 'TimeInvoice');
        $this->route->addRoute('timeinvoice/settings/save', 'TimeInvoiceSettingsController', 'save', 'TimeInvoice');
        // Its own rule: the old shared name SettingsController took core's admin rule; this one would fall to the app-user default (#7337).
        $this->applicationAccessMap->add('TimeInvoiceSettingsController', '*', Role::APP_ADMIN);

        // Model routing (AiConnector 1.4.0+): the hook is core, so registering works without AiConnector.
        $this->hook->on('aiconnector:features', fn () => [
            ['id' => 'timeinvoice.cover_note', 'label' => t('Invoice cover note'), 'plugin' => 'TimeInvoice'],
        ]);

        // Entry points.
        $this->template->hook->attach('template:project:sidebar', 'TimeInvoice:invoice/sidebar');
        $this->template->hook->attach('template:header:dropdown', 'TimeInvoice:invoice/header_dropdown');
        // Harbor's launcher and command palette list the invoices from this entry.
        $this->hook->on('kit:apps', static fn (): array => [[
            'id' => 'timeinvoice.invoices',
            'label' => t('Invoices'),
            'icon' => 'file-text-o',
            'route' => ['InvoiceController', 'list', 'plugin' => 'TimeInvoice'],
            'keywords' => ['billing', 'clients', 'payments', 'pdf', 'time'],
        ]]);
        $this->hook->on('template:config:sidebar', ['template' => 'TimeInvoice:config/sidebar']);
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $controller === 'TimeInvoiceSettingsController' && $plugin === 'TimeInvoice' ? ['settings'] : []
        );

        // Assets (CSP-safe external files).
        $this->hook->on('template:layout:css', ['template' => 'plugins/TimeInvoice/Assets/css/timeinvoice.css']);
        $this->hook->on('template:layout:js', ['template' => 'plugins/TimeInvoice/Assets/js/timeinvoice.js']);
    }

    /** Defensive dependency gate: TimeReport registers timeReportModel on the container. */
    public function requiresTimeReport(): bool
    {
        return isset($this->container['timeReportModel']);
    }

    /** Local handlers behind mcp-tools.json, called by the McpServer plugin when it is installed. */
    public function getMcpHandlers(): array
    {
        $invoices = new McpInvoices($this->container);
        return [
            'listInvoices' => $invoices->listInvoices(...),
            'showInvoice' => $invoices->showInvoice(...),
            'previewInvoice' => $invoices->previewInvoice(...),
            'createDraft' => $invoices->createDraft(...),
            'updateDraft' => $invoices->updateDraft(...),
        ];
    }

    /** Without TimeReport there are no hours to bill, so there are no tools either. */
    public function isMcpProviderEnabled(): bool
    {
        return $this->requiresTimeReport();
    }

    public function isPhpCompatible(?int $versionId = null): bool
    {
        return ($versionId ?? PHP_VERSION_ID) >= 80400;
    }

    public function getPluginName(): string        { return 'TimeInvoice'; }
    public function getPluginAuthor(): string      { return 'Carmelo Santana'; }
    public function getPluginVersion(): string     { return '1.7.0'; }
    public function getPluginLicense(): string     { return 'MIT'; }
    public function getPluginHomepage(): string    { return 'https://github.com/carmelosantana/kanboard-time-invoice'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }

    public function getPluginDescription(): string
    {
        return t('Generate polished PDF invoices from your TimeReport hours: pick a project and date range, roll up line items by task, day or week, set rate and tax, and track invoices through draft, issued and paid with stable per-year numbering.');
    }
}
