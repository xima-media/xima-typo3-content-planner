/**
* Module: @xima/ximatypo3contentplanner/record-list-status
*
* Handles status changes in record list dropdowns and in the
* multi-record selection bar via AJAX, then refreshes the list.
*/
import AjaxRequest from "@typo3/core/ajax/ajax-request.js"
import RegularEvent from "@typo3/core/event/regular-event.js"
import Viewport from "@typo3/backend/viewport.js"
import {MultiRecordSelectionAction} from "@typo3/backend/multi-record-selection-action.js"
import {sudoModeInterceptor} from "@typo3/backend/security/sudo-mode-interceptor.js"
import Notification from "@xima/ximatypo3contentplanner/notification.js";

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
        const href = item.getAttribute('href')
        const isReset = item.hasAttribute('data-content-planner-status-reset')
        this.changeStatus(href, isReset)
      })
    })
  }

  changeStatus(url, isReset = false) {
    new AjaxRequest(url)
      .get()
      .then(result => this.handleResult(result.response.ok, isReset))
      .catch(error => this.handleError(error, isReset))
  }

  changeStatusOfSelection(detail) {
    const uids = MultiRecordSelectionAction.getEntityIdentifiers(detail)
    if (!uids.length) {
      return
    }

    const {tableName, field, status} = detail.configuration
    const isReset = !status
    const records = Object.fromEntries(uids.map(uid => [uid, {[field]: isReset ? '' : status}]))

    new AjaxRequest(TYPO3.settings.ajaxUrls.record_process)
      .addMiddleware(sudoModeInterceptor)
      .post({data: {[tableName]: records}})
      .then(async result => {
        const response = await result.resolve()
        if (response.hasErrors) {
          response.messages.forEach(message => top.TYPO3.Notification.error(message.title, message.message))
        }
        // Records without errors are already saved, so the list is refreshed either way
        this.handleResult(!response.hasErrors, isReset)
      })
      .catch(error => this.handleError(error, isReset))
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
