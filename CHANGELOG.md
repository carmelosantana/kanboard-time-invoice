# Changelog

## 1.7.0 — 2026-12-19

- Agents can list and read invoices, preview a total, and prepare drafts over MCP with `timeinvoice_invoices` and `timeinvoice_draft`. Issuing, marking paid and deleting stay with a person. Needs McpServer 0.7.0.
- The invoice form shows an error for an impossible, blank or reversed date range, a negative rate, or a value over its limit. Before, a bad date saved this month instead.
- The outstanding amount is shown per currency. Before, different currencies were added together.
- Replaying an upgrade no longer restores deleted invoices or overwrites newer project settings.

## 1.6.0 — 2026-12-11

- List Invoices in Harbor's app launcher.
- Status colours follow the theme; totals sit in a card.

## 1.5.0 — 2026-11-30

- The invoice settings page uses Harbor's settings kit: three sections, described fields with units, and one save bar. It falls back to plain Kanboard forms without Harbor.
- The tax rate field accepts three decimals again (step 0.001), so rates like 8.875 can be saved.
- Recommends Harbor 2.3.0.

## 1.4.0 — 2026-11-30

- AI cover notes are attributed for Purser: each request carries the `timeinvoice.cover_note` feature and the invoice's project. The AiConnector recommendation asks for 1.7.0; AiConnector 1.4–1.6 still writes cover notes, without Purser attribution.
