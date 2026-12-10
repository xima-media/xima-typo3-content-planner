/**
* Module: @content-planner/record-list-status
*
* Handles status changes in record list dropdowns and in the
* multi-record selection bar via AJAX, then refreshes the list.
*/
import AjaxRequest from "@typo3/core/ajax/ajax-request.js"
import RegularEvent from "@typo3/core/event/regular-event.js"
import Viewport from "@typo3/backend/viewport.js"
import {MultiRecordSelectionAction} from "@typo3/backend/multi-record-selection-action.js"
import Notification from "@content-planner/notification.js";

const BULK_STATUS_ACTION = 'contentPlannerStatus'

class RecordListStatus {
  constructor() {
    this.initEventListeners()

    // Re-initialize after page content changes
    document.addEventListener('typo3-module-loaded', () => {
      this.initEventListeners()
    })

    // The core dispatches this for the multi-record selection bar with the checked rows only
    new RegularEvent('multiRecordSelection:action:' + BULK_STATUS_ACTION, event => {
      this.changeStatusOfSelection(event.detail)
    }).bindTo(document)
  }

  initEventListeners() {
    document.querySelectorAll('[data-content-planner-status-change]').forEach(item => {
      if (item.hasAttribute('data-content-planner-status-initialized')) {
        return
      }
      item.setAttribute('data-content-planner-status-initialized', 'true')

      item.addEventListener('click', event => {
        event.preventDefault()
        // Folders have their own endpoint and keep the link, records post to the state endpoint
        if (item.dataset.contentPlannerTable) {
          const {contentPlannerTable: table, contentPlannerUid: uid, contentPlannerStatus: status} = item.dataset
          this.changeRecordStatuses(table, [uid], status)
          return
        }
        this.changeStatus(item.getAttribute('href'), item.hasAttribute('data-content-planner-status-reset'))
      })
    })
  }

  changeStatus(url, isReset = false) {
    new AjaxRequest(url)
      .get()
      .then(result => this.handleResult(result.response.ok, isReset))
      .catch(error => this.handleError(error, isReset))
  }

  /**
   * One request per record: the state endpoint changes a single record. The list is refreshed
   * once, whatever the outcome, because records that went through are already saved.
   */
  changeRecordStatuses(table, uids, status) {
    const requests = uids.map(uid => new AjaxRequest(TYPO3.settings.ajaxUrls.ximatypo3contentplanner_state)
      .post({table, uid, status})
      .then(result => result.response.ok)
      .catch(error => {
        console.error('Failed to change status of ' + table + ':' + uid, error)
        return false
      }))

    Promise.all(requests).then(results => this.handleResult(results.every(Boolean), !Number(status)))
  }

  changeStatusOfSelection(detail) {
    const uids = MultiRecordSelectionAction.getEntityIdentifiers(detail)
    if (!uids.length) {
      return
    }

    const {tableName, status} = detail.configuration
    this.changeRecordStatuses(tableName, uids, status || 0)
  }

  handleResult(success, isReset) {
    Notification.message(
      isReset ? 'status.reset' : 'status.changed',
      success ? "success" : "failure"
    )

    top.document.dispatchEvent(new CustomEvent("typo3:pagetree:refresh"))
    top.document.dispatchEvent(new CustomEvent("typo3:filestoragetree:refresh"))
    Viewport.ContentContainer.refresh()
  }

  handleError(error, isReset) {
    console.error('Failed to change status:', error)
    Notification.message(isReset ? 'status.reset' : 'status.changed', 'failure')
  }
}

export default new RecordListStatus()
