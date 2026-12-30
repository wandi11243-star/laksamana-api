# ADR-0013: Recruitment keeps Kandidat apart from Lamaran, hands Pekerja Harian to DW, and runs AI on the VPS

Date: 2026-11-07. Status: accepted (owner brainstorm). Amends decisions **R1–R4** of `docs/modules/hris.md`.

## Context

B5 built manpower requests, vacancies, applicants and an AI screening stub. The owner now wants recruitment used for real, with an archive HR can search later, both Karyawan and Pekerja Harian, a public application website, and AI reading of CVs including scans.

Facts checked on 2026-11-07, from local restores of backups (DW dump 2026-10-06, production core dump 2026-10-21):

- `hris_pelamar` is empty in production and no legacy database has a recruitment table, so nothing needs importing.
- Pekerja Harian live in `dw_pekerja` in the legacy DW database, with a unique `no_hp`. Core `pekerja_harian` is an import copy, and ADR-0006 holds the DW cutover.
- `dw_permintaan` already carries Kepala Divisi requests for workers on a given shift.
- `queue:work` is not available on cPanel and whether its cron can run the scheduler is still unconfirmed. A VPS already serves the face proof (ADR-0011).

## Decision

1. **Kandidat and Lamaran are separate.** A Kandidat is one person, matched by normalised phone number. A Lamaran is that person applying to one Lowongan. `hris_pelamar` evolves into this in Phase 2. The Arsip Kandidat is the searchable list of Kandidat, HR only.
2. **Every Lowongan comes from a Permintaan Tenaga, including one HR opens itself.** HR opening directly creates a Permintaan Tenaga with its final numbers already filled, so one approval rule and one audit trail cover both routes.
3. **Who approves is a setting.** `rekrutmenPenyetuju` is a list of User ids. Empty means HR's own check is final. Otherwise one person on the list must approve, and a superadmin may stand in. Only a module admin can change it.
4. **Approval makes a draft Lowongan; HR publishes it.** Approved need and public posting are separate acts.
5. **Cost is HR's.** Only HR and approvers see it. A Kepala Divisi states how many people they need and sees the final number with its reason, never cost or Kandidat. Kepala Divisi do not take part in interviews.
6. **Pekerja Harian recruitment adds people to the DW pool.** A hire goes through `DwService::savePekerja` and never writes core `pekerja_harian`. A need for workers on a given shift stays a `dw_permintaan`.
7. **Provider AI may receive original CV files, and only after consent is recorded.** It reads a CV into a profile first, then scores criteria from the professional part only, without photo or identity. AI output is advice with quoted evidence and never changes a stage.
8. **AI runs when HR presses a button, on a VPS worker.** The API records the task and the worker collects it over HTTPS with its own machine credentials. No part of AI depends on a queue worker or cron on cPanel.
9. **Retention of the Arsip Kandidat is a setting**, replacing the fixed 12 months in R4. Automatic deletion still needs a scheduled run.

## Consequences

- Fixed Owner approval in R1 is gone. With an empty list nobody outside HR checks HR's cost, so every change to number and cost must stay in the audit log.
- Writing to the DW database from `laksamana-api` in production is not yet proven. Check the connection's write rights before the Pekerja Harian hire path is built.
- A CV uploaded by HR has no consent trail. AI stays disabled on it until HR marks that the person agreed.
- The legal wording of consent, retention length and cross-border transfer still need review by a lawyer before the public website and AI go live.
- The AI provider is chosen in Phase 5 behind the existing `CvScreener` interface, by testing with synthetic CVs.

## Alternatives rejected

- **Fixed approval chain HR → Owner:** the owner wants HR able to decide alone when the setting is empty.
- **A direct Lowongan with no Permintaan Tenaga:** HR could then bypass a required approver.
- **OCR worker before the model, redacting everything first:** no longer needed once the owner allowed original CVs at the provider. The two-step read keeps photo and identity out of scoring.
- **Workers applying into core `pekerja_harian`:** it would create a second source of truth while DW still runs on the legacy database.

## Amendment 2026-11-09

- Phone numbers are no longer unique per Kandidat. Shared family numbers are allowed; a match only warns HR. HR searches by name.
- Retention is one setting, 12 months by default, counted from the last activity.
- Hiring past the quota is allowed after an explicit warning and confirmation.
- Diterima is only a marker in Phase 2. Conversion happens in Phase 3.


## Amendment 2026-11-10

- Karyawan conversion creates the account, Karyawan record and base pay, then starts onboarding as one resumable action.
- Pekerja Harian conversion calls `savePekerja` without an id; it links an existing DW row only when HR selects the row with the same normalized phone number.

## Amendment 2026-12-29

- The owner chose AI for reading CVs, started only by HR on the **Analisa CV** page, which compares each chosen CV with the open vacancies.
- The provider is NusaRouter with Claude Haiku 5.5, both chosen by the owner, who already has an account. This model runs abroad, so the cross-border review above applies.
- It runs in the API request itself, not on a VPS worker (changes decision 8): Konten already calls its provider this way, and one press is one call.
- Only text without identity is sent, never the original file (narrower than decision 7), in one step instead of two.
- A vacancy can have must-haves. The AI only sets apart who clearly fails one; HR archives them with a press and can undo it. Archiving on its own was not chosen: the owner wants AI as help, and a good candidate can miss a requirement on paper.
- HR confirms the candidate's consent on each press. The website consent text does not mention AI yet; a lawyer still has to review the wording and the cross-border transfer.
