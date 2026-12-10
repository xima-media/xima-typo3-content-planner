..  include:: /Includes.rst.txt

..  _upgrade-guide:

=============
Upgrade guide
=============

..  contents:: Table of Contents
    :local:
    :depth: 2

This page documents breaking changes for extension authors who consume this
extension's public PHP API (events, repositories, models).

3.0.0
=====

Status and assignee move into a record state table
--------------------------------------------------

Status and assignee are stored in the new table
``tx_ximatypo3contentplanner_record_state``, one row per planned record, and nowhere else. The
fields ``tx_ximatypo3contentplanner_status`` and ``tx_ximatypo3contentplanner_assignee`` are removed
from the TCA of pages, content elements, files, folders and every table registered through
``ExtensionUtility::addContentPlannerTabToTCA()``, which now only adds the comments field. The form
has no "Content Planner" tab anymore and the DataHandler does not know the two fields. A datamap that
contains them is ignored, so an integration that set a status or assignee through the DataHandler
has to call ``PlannerUtility::updateStatusForRecord()`` or
``Xima\XimaTypo3ContentPlanner\Service\RecordStateService::write()`` instead. The columns stay in
``ext_tables.sql`` for the upgrade wizard below and are no longer written. The page tree, the records
module, the status counts, the page tree facets, ``RecordRepository::findByUid()`` and ``findByPid()``
and the readers of files and folders (``SysFileMetadataRepository``, ``FolderStatusRepository``)
read the state table. They return status and assignee as integers, ``0`` for none, and
``findByPid()`` only lists records that have a status row. Removed:
``SysFileMetadataRepository::updateStatus()``, ``RecordRepository::updateStatusByUid()``,
``RecordStateService::sync()`` and ``mirror()``, ``LiveStatusWriter``,
``AssignmentHistoryRepository`` (the record modal reads who assigned a record and when from the
state table), ``StatusRegistry::getStatus()`` and ``getAssignableUsers()`` and
``UrlUtility::getContentStatusPropertiesEditUrl()``, together with the "Edit properties" links,
which led to the removed form tab. ``RecordStateService::write()`` skips records that do not exist
and tables that are not registered.

A status or assignee that was changed in a workspace applied to the live record before and still does.
Undeleting a record does not bring its status back: the state row is removed when the record is
deleted, like its comments.

After updating, run the database schema update, then the upgrade wizard once::

   vendor/bin/typo3 extension:setup
   vendor/bin/typo3 upgrade:run xima_typo3_content_planner_recordState

The wizard copies status and assignee of every record that has one, including hidden records.
Records marked as deleted and workspace versions are skipped, the live record carries the state.
Pages, content elements, files and folders are copied even if their support is switched off in
the extension configuration. Rows that already exist are not touched. The wizard is not repeatable, because
a record whose status and assignee were both cleared afterwards has no state row and a second run
would copy the old column values back. ``typo3 upgrade:list`` shows the wizard, it is also available in the Admin Tools upgrade
module. Copied rows carry the last change of the record as their time and no user.

Run the wizard before you apply database changes that remove unused columns. Tables registered by
other extensions lose their two columns with the TCA, a schema update that removes them before the
wizard ran drops the status and assignee of those records.

The record modal changes status and assignee through ``RecordStateChanger::change()`` instead of
the DataHandler. The new AJAX route ``ximatypo3contentplanner_state`` (``StateController``) does the
same for other callers. Both check what the DataHandler checked for a record update (the table in the
modify list, the edit permission on the page, language access and edit lock), but no longer the
field right on the status and assignee fields, which no longer exist as TCA fields. The
permissions of the extension (change, unset, assign) apply as before, and an assignee has to be a user
who may be assigned.

The status menus, the header, the list and the assignee modal post to that route as well, they no
longer link to the ``tce_db`` route. Changes made this way do not write a history entry or touch
``tstamp`` of the record, the state table keeps ``changed_at`` and ``changed_by``. Removed:
``SelectionUriBuilder::buildUriForStatusChange()``, ``UrlUtility::assignToUser()`` and the
``resetUrl`` and ``url`` entries of ``StatusOptionsBuilder::build()``, which takes the current status
only. The status entries of the selection services carry ``data-content-planner-table``,
``data-content-planner-uid`` and ``data-content-planner-status`` instead of a link.

Page tree without XCLASS
------------------------

The status labels in the page tree no longer need an override of core's page tree
``TreeController``. ``Configuration::overrideClasses()`` and
``Xima\XimaTypo3ContentPlanner\Controller\TreeController`` are removed, remove calls and
subclasses of them. ``RecordRepository`` takes the ``RecordStateRepository`` as second constructor
argument and ``AfterPageTreeItemsPreparedListener`` takes it together with the ``CommentRepository``,
both are autowired. See :ref:`page-tree-integration`.

Dashboard widgets merged into "Key figures"
-------------------------------------------

The widgets ``contentPlanner-current`` (Current Assignee), ``contentPlanner-todo`` (ToDo) and
``contentPlanner-mywork`` (My work) are removed. The new widget ``contentPlanner-kpi`` shows
the three figures assigned to me, open to-dos and open comments side by side, each linking
to the records module with the matching filter. The dashboard preset uses it instead of
``contentPlanner-current``.

Dashboards that contain a removed widget lose it and have to add ``contentPlanner-kpi``
manually. ``ContentStatusWidget`` no longer accepts the options ``currentUserAssignee``,
``todo`` and ``myWork`` and no longer takes ``RecordRepository`` and ``UriBuilder`` as
constructor arguments.

``Status`` is now a readonly DTO
---------------------------------

``Xima\XimaTypo3ContentPlanner\Domain\Model\Status`` no longer extends
Extbase's ``AbstractEntity``. It is now a plain, ``final readonly`` value
object hydrated directly from the database by
``Xima\XimaTypo3ContentPlanner\Domain\Repository\StatusRepository``.

This affects the payload of two PSR-14 events:

-   ``StatusChangeEvent::getPreviousStatus()`` / ``getNewStatus()``
-   ``PrepareStatusSelectionEvent::getCurrentStatus()``

All of ``Status``'s existing getters (``getUid()``, ``getTitle()``,
``getIcon()``, ``getColor()``, ``getColoredIcon()``) are unchanged, so most
event listeners that only read these values require no changes.

What changed in practice:

-   ``Status`` can no longer be constructed via Extbase's zero-argument
    constructor followed by setters (``setTitle()``, ``setIcon()``,
    ``setColor()``) - it is now constructed with named, readonly constructor
    arguments: ``new Status(uid: 1, title: 'Draft', icon: 'flag', color: 'blue')``.
-   ``Status`` can no longer be persisted, queried, or otherwise touched via
    Extbase's ``QueryInterface``/``Repository`` API.
-   Because ``Status`` is ``final``, it can no longer be mocked with
    ``$this->createMock(Status::class)`` in tests - construct a real
    instance instead.

If your listener only reads status data via the getters above, no changes
are required.

``RecordRepository::findAllByFilter()`` now returns a ``PaginatedResult``
------------------------------------------------------------------------

``Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordRepository::findAllByFilter()``
no longer returns a bare array of records. It returns
``Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\PaginatedResult``, a small
readonly envelope with two public properties:

-   ``items``: the same list of records as before, already permission-filtered
    and truncated to ``$maxResults``.
-   ``hasMore``: ``true`` when more records the current backend user is
    allowed to see exist beyond the returned page.

This closes a bug where the SQL ``LIMIT`` was applied *before* permission
filtering, so a restricted backend user could see far fewer than
``$maxResults`` records (or none) even though matches existed further down the
result set. The fix over-fetches beyond the page size (see
``RecordRepository::FILTER_OVERFETCH_FACTOR``/``FILTER_OVERFETCH_CAP``) and
applies the permission check before truncating to the final page. If a whole
over-fetched window turns out to be invisible to the current user, the next
window is pulled rather than reporting a short page, up to
``FILTER_MAX_BATCHES`` windows. That bound keeps a pathological ratio of
invisible rows from turning one request into an unbounded scan; only beyond it
can ``hasMore`` still under-report.

Records are now ordered by ``tstamp DESC, tablename ASC, uid ASC`` instead of
``tstamp DESC`` alone. Paging by offset needs a total order, and records
sharing a timestamp previously came back in an order the database was free to
vary between queries.

If you call ``findAllByFilter()`` directly, replace:

..  code-block:: php

    $records = $recordRepository->findAllByFilter(...);
    foreach ($records as $record) { ... }

with:

..  code-block:: php

    $result = $recordRepository->findAllByFilter(...);
    foreach ($result->items as $record) { ... }
    // $result->hasMore tells you whether to show a "more results" indicator.

The JSON payload of the records AJAX route changed accordingly, from a bare
array to ``{"items": [...], "hasMore": false}``. That route is now
``ximatypo3contentplanner_latestrecords`` (``RecordController::latestAction()``),
takes no filter parameters any more and always returns the 20 latest records.

Status/assignee/comment display now defaults to compact doc header chips
--------------------------------------------------------------------------

The extension configuration gained a new ``headerDisplayMode`` setting with
two values: ``chip`` (the new **default**) and ``banner`` (the previous
behaviour, up to and including 2.x).

-   In **chip** mode, the status dropdown, an assignee button and a comment
    button are shown as a compact trio in the record edit form's doc header
    button bar (via ``ModifyButtonBarEventListener``). Content elements in
    the page module get a 3px left accent border, a status dot and a mini
    comment badge instead of a full-surface overlay. The previous full-width
    banner above the module content, and the injected ``<style>`` overlay in
    the page module, are no longer rendered.
-   In **banner** mode, ``RecordEditModifier`` (record edit form) keeps the
    full-width banner of pre-3.0. Content elements in the page module get the
    status strip of the other modes instead of the injected ``<style>``
    overlay, which was removed together with ``WebLayoutModifier``. Set ``headerDisplayMode = banner`` in the extension
    configuration to keep that layout, e.g. for migration projects that rely
    on the added prominence of the full-width banner. The banner itself was
    slimmed down in 3.0, see `Design refresh of the backend UI`_ below.

This is a purely visual/configuration change; no PHP API (events,
repositories, models) is affected.

JavaScript module specifiers renamed
------------------------------------

The import map prefix of the extension's JavaScript modules changed from
``@xima/ximatypo3contentplanner/`` to ``@content-planner/``. Own code that imports one of
the modules, for example ``@xima/ximatypo3contentplanner/comments-list-modal.js``, has to
use the new prefix. ``Xima\XimaTypo3ContentPlanner\Configuration::JAVASCRIPT_MODULE_PREFIX``
holds the current value. The namespace, the extension key and the table names did not change.

Design refresh of the backend UI
--------------------------------

The backend UI follows a binding set of design rules in 3.0
(``docs/design/rules.md``). The following changes matter if you override
templates, listen to events or style the extension from your own assets.

**Dashboard.** The "Key figures" widget now spans the whole width of the
dashboard. The "Status" widget lost its search and filter: that is what the
records module is for, and the widget links there. The option ``useFilter``,
the partial ``WidgetFilter.html`` and the module ``@content-planner/filter-status``
(now ``@content-planner/status-widget``, without the filter code) are gone.
The assignee of a record that the CLI user is assigned to reads "System".

**Colours.** Status tones are derived from the configured colour instead of
using fixed alpha values: ``_variables.css`` defines ``--cp-tint``,
``--cp-text``, ``--cp-edge`` and ``--cp-border`` for every element that carries
a ``content-planner-status`` class, and the ``--content-planner-color-*-light``
and ``--content-planner-color-highlight*`` custom properties are gone.
``Xima\XimaTypo3ContentPlanner\Configuration\Colors::get()`` lost its second
parameter (``$transparency``). Use ``Colors::getTint()`` for backgrounds and
``Colors::getEdge()`` for dots, flags and edges instead. The status icons use
the edge tone as well.

**Doc header group.** Status, assignee and comments are one button group now.
The assignee and comments buttons are ``GenericButton`` instances (they were
``LinkButton``) and carry ``data-*`` attributes as ordinary attributes, so
``getDataAttributes()`` no longer returns them. If you modify the button bar
through ``ModifyButtonBarEvent``, read the last group of the ``right`` position
instead of expecting three separate groups.

**Templates.** ``Backend/Header/HeaderInfo.html`` (``banner`` and ``docked``)
lost its "Status:" prefix and shows assignee, comments and to-dos as text
buttons instead of icon buttons with count pills. The status strip above a
content element moved into its own template,
``Backend/Header/StatusStrip.html``, and no longer uses ``HeaderInfo.html``.
Content elements no longer offer the watch toggle in the strip, the record
modal still does. If you override one of these templates, compare it with the
new version.

**Lists.** Rows in the record list and the file list carry a status edge on
their first cell instead of a tinted row, and the status dropdown shows the
status name (or "Set status"). The folder banner in the file list only appears
in ``banner`` mode.

**Labels.** Several labels changed to match the terminology of the design
rules ("Unassigned" instead of "-- Not assigned --", "No status" instead of
"-- stateless --", "to-dos" instead of "ToDo(s)", "Remove status" instead of
"Reset Status"). The CLI user is shown as "System". Translations of the
changed keys have to be adjusted if you override them.

**Records module.** The module shows its quick filters as toggle chips, keeps the
filters inline and has no removable filter chips and no "More filters" panel
anymore. The row shows the status as a badge, the page path instead of the site,
an "Assigned to you" tag instead of a tinted row and an "Activity" column. The
labels ``filter.moreFilters``, ``records.presets.*`` and ``records.chips.*`` are
gone. ``StatusItem::toArray()`` gained the keys ``statusColor``,
``statusIconIdentifier``, ``commentsName``, ``todoName``, ``pagePath``,
``commentsCount``, ``todoResolved`` and ``todoTotal``, none of the existing keys
changed.
