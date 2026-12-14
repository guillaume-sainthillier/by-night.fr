---
paths:
    - 'src/Transfer/**'
    - 'tests/Transfer/**'
    - 'src/Controller/PersonalSpace/Transfer/**'
    - 'templates/personal-space/transfers/**'
    - 'assets/js/pages/event_transfers.ts'
    - 'src/Entity/EventImport.php'
    - 'src/Entity/EventExport.php'
    - 'src/Repository/EventImportRepository.php'
    - 'tests/Repository/EventImportRepositoryTest.php'
    - 'src/Security/Voter/ImportVoter.php'
    - 'src/Security/Voter/ExportVoter.php'
    - 'src/Command/TransfersCleanupCommand.php'
---

# Members' Event Import / Export

`/espace-perso/organisateurs/{publisher}/imports` and `…/exports` (`App\Controller\PersonalSpace\Transfer\ImportController` / `ExportController`, a page each with its history fragment; `ImportVoter`/`ExportVoter` keep each job to its member, and a job is only reached on its publisher's pages; templates under `personal-space/transfers/{import,export}/`; the upload is the shared `.dropzone`, which takes what its field's `accept` allows) let a member import their events from a spreadsheet and export them; both run on a worker (`transfers` transport, `messenger-transfers` program) and their pages follow them live through the member's Mercure channel (`TransferNotifier`), reading their server-rendered fragment again on each update (`assets/js/pages/event_transfers.ts`).

- **Columns** (`App\Transfer\Sheet\EventColumn`): one list for the template, the exports and the imports, found by header (case, accents). Rows sharing an ID, or without one a "Référence externe" (`Event::$externalReference`, unique per publisher), are one event, a row per session; a row with neither is refused (it would be created twice next time). CSV (`;`, UTF-8 BOM; reads `,`/tab and Windows-1252) and XLSX through OpenSpout, 1000 rows at most
- **Check** (`EventImportChecker`, `CheckEventImport`): nothing written. Each event is read by `EventRowMapper` into what the event form would send (a new `MemberEventPublisher::createDto()`, or `EventDtoFactory` over the member's event) and judged as the form is (validator + `DoctrineEventHandler::judge()`); possible duplicates are warnings. It stores two files next to the upload in the private `transfers.storage`: the rows it kept and the rows it refused with an "Erreurs" column
- **Import** (`EventImportRunner`, `RunEventImport`): reads the check's kept rows (what was checked is what is imported; that file leaves the refused and blank rows out, so the check records each kept row's row in the member's file, `EventImport::$keptRows`, and the report names those), maps them again, saves them in batches with `MemberEventPublisher::saveImported()` (new events are the member's publisher's and drafts unless "Brouillon" says "non", their author goes). An unchanged event is skipped; a run again (resumed after a crash) finds its events by ID/reference. A column the file lacks is left alone; an empty "Image (URL)" keeps the picture, one of our data host's (an export's) too
- **Export** (`EventExporter`, `RunEventExport`): the member's events of a scope, as the import's columns (CSV/XLSX, so export → edit → import updates them) or as a calendar (ICS, `EventCalendarWriter`)
- A member runs one job at a time; starting an import is a conditional UPDATE (`EventImportRepository::transition()`). `app:transfers:cleanup` (daily host cron) fails the jobs stuck for 2 h and deletes those older than 30 days with their files
