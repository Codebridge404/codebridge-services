<!--
Author: CodeBridges
Date: 2026-12-18
Task: Public README Sanitization
-->

# CodeBridges Services

The modular backend platform powering **CodeBridges**, a multi-tenant Enterprise Resource Planning (ERP) and business operations suite designed for small, medium, and multi-branch organizations.

---

## Overview

CodeBridges Services provides the core business APIs, tenant isolation, security controls, and real-time operational processing behind the CodeBridges platform. The backend is structured into dedicated, independently scalable service domains so organizations can enable only the modules they need.

---

## Core Service Domains

- **Identity & Access (`auth-service`)**
  - Multi-tenant organization onboarding, workspace management, and subscription plan enforcement.
  - Authentication, role-based access control (RBAC), and multi-branch access scoping.
  - Human Resource Management (HRM), employee directories, attendance, leave tracking, payroll, and document management.
  - Meeting room scheduling, equipment reservations, agendas, and approval workflows.
- **Operations & Commerce (`operations-service`)**
  - Point of Sale (POS), shift and register management, Kitchen Display System (KDS), and Customer-Facing Display (CFD).
  - Multi-warehouse inventory tracking, stocktakes, transfers, purchase orders, suppliers, and expiry monitoring.
  - Financial & Accounting: chart of accounts, double-entry journals, invoices, vendor bills, bank reconciliation, and financial reporting.
  - Customer Relationship Management (CRM), loyalty profiles, gift cards, and unified payment processing (including Bakong KHQR).

---

## High-Level Architecture

```mermaid
graph LR
    Client["Web & POS Clients"] --> Gateway["API Gateway"]
    Gateway --> Identity["Identity & Access Domain"]
    Gateway --> Operations["Operations & Commerce Domain"]
    Identity --> Data["Isolated Data & Cache Layer"]
    Operations --> Data
```

---

## Platform Highlights

- **Multi-Tenant Isolation**: Strict tenant-level data separation across organizations and branches.
- **Modular Capabilities**: Enable or disable business modules per organization and subscription tier.
- **Bilingual Support**: Built to support English and Khmer (`EN` / `KM`) workflows and reporting.
- **Localized Payments & Compliance**: Support for USD/KHR dual-currency operations, Bakong KHQR, and regional payroll/tax reporting.
- **Auditability & Security**: Role-based permissions, session controls, and activity audit logging.

---

## Documentation & Support

For end-user guides, module walkthroughs, and release notes, please refer to the official CodeBridges documentation.

Internal deployment configurations, infrastructure details, and developer operations are maintained separately and are not published in this repository.

---

## License

Copyright © CodeBridges. All rights reserved unless otherwise specified in the repository license.
