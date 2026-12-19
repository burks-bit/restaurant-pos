<template>
  <AuthenticatedLayout>
    <!-- Fills the viewport under the header: only the table scrolls, not the page. -->
    <div class="flex flex-col h-[calc(100vh-8rem)] min-h-[24rem]">
      <div class="flex flex-wrap items-end justify-between gap-3 mb-4">
        <div>
          <h1 class="text-2xl font-semibold text-gray-900">Audit Logs</h1>
          <p class="text-sm text-gray-500">
            Who created, changed or deleted records, with the original and new values.
          </p>
        </div>

        <form class="flex flex-wrap items-end gap-2" @submit.prevent="applyFilters">
          <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">From</label>
            <input type="date" v-model="startDate" class="border rounded px-2 py-1.5 text-sm" />
          </div>
          <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">To</label>
            <input type="date" v-model="endDate" class="border rounded px-2 py-1.5 text-sm" />
          </div>
          <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Action</label>
            <select v-model="event" class="border rounded px-2 py-1.5 text-sm pr-8">
              <option value="">All</option>
              <option value="created">Created</option>
              <option value="updated">Updated</option>
              <option value="deleted">Deleted</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Module</label>
            <select v-model="module" class="border rounded px-2 py-1.5 text-sm pr-8">
              <option value="">All modules</option>
              <option v-for="name in modules" :key="name" :value="name">{{ name }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Search</label>
            <input
              type="text"
              v-model="search"
              placeholder="User, record or ID"
              class="border rounded px-2 py-1.5 text-sm w-44"
            />
          </div>
          <button
            type="submit"
            :disabled="loading"
            class="px-3 py-1.5 rounded bg-teal-700 text-white text-sm hover:bg-teal-800 disabled:opacity-50"
          >
            Apply
          </button>
          <button
            type="button"
            @click="showToday"
            class="px-3 py-1.5 rounded border text-sm hover:bg-gray-100"
          >
            Today
          </button>
          <button
            type="button"
            @click="resetFilters"
            class="px-3 py-1.5 rounded border text-sm hover:bg-gray-100"
          >
            Reset
          </button>
        </form>
      </div>

      <div class="flex-1 min-h-0 bg-white rounded-lg shadow overflow-auto" :class="{ 'opacity-60': loading }">
        <table class="min-w-full text-sm border-collapse">
          <thead class="sticky top-0 z-10 bg-gray-100">
            <tr class="text-left text-xs font-semibold uppercase text-gray-700 whitespace-nowrap">
              <th class="px-3 py-2 border-b">Date / Time</th>
              <th class="px-3 py-2 border-b">User</th>
              <th class="px-3 py-2 border-b">Action</th>
              <th class="px-3 py-2 border-b">Module</th>
              <th class="px-3 py-2 border-b">Record</th>
              <th class="px-3 py-2 border-b">Summary</th>
              <th class="px-3 py-2 border-b text-center">Details</th>
            </tr>
          </thead>

          <tbody>
            <tr v-if="!logs.data.length">
              <td colspan="7" class="px-3 py-10 text-center text-gray-500">
                No audit records for the selected filters.
              </td>
            </tr>

            <tr v-for="log in logs.data" :key="log.id" class="align-top border-b hover:bg-gray-50">
              <td class="px-3 py-2 whitespace-nowrap text-gray-700">{{ formatDateTime(log.created_at) }}</td>
              <td class="px-3 py-2 whitespace-nowrap">
                <div class="font-medium text-gray-900">{{ log.user_name }}</div>
                <div v-if="log.user_role" class="text-xs text-gray-500">{{ log.user_role }}</div>
              </td>
              <td class="px-3 py-2">
                <span :class="['px-2 py-0.5 rounded text-xs font-semibold capitalize', eventClass(log.event)]">
                  {{ log.event }}
                </span>
              </td>
              <td class="px-3 py-2 whitespace-nowrap text-gray-700">{{ log.module }}</td>
              <td class="px-3 py-2">
                <div class="font-medium text-gray-900">{{ log.record_label ?? '—' }}</div>
                <div v-if="log.record_id" class="text-xs text-gray-500">ID {{ log.record_id }}</div>
              </td>
              <td class="px-3 py-2 text-gray-600 max-w-xs truncate" :title="changeSummary(log)">
                {{ changeSummary(log) }}
              </td>
              <td class="px-3 py-2 text-center">
                <button
                  type="button"
                  @click="openLog(log)"
                  class="inline-flex items-center gap-1 px-2 py-1 text-xs rounded bg-teal-700 text-white hover:bg-teal-800"
                >
                  <i class="fa fa-eye"></i> View
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="flex flex-wrap items-center justify-between gap-2 pt-3">
        <span class="text-sm text-gray-600">{{ rangeLabel }}</span>

        <nav v-if="logs.last_page > 1" class="flex flex-wrap items-center gap-1">
          <button
            v-for="(link, index) in pageLinks"
            :key="index"
            type="button"
            :disabled="!link.url || link.active || loading"
            @click="goToPage(link.url)"
            :class="[
              'min-w-[2.25rem] px-2 py-1 rounded border text-sm',
              link.active ? 'bg-teal-700 text-white border-teal-700' : 'bg-white hover:bg-gray-100',
              !link.url ? 'opacity-40 cursor-not-allowed' : '',
            ]"
          >
            {{ link.label }}
          </button>
        </nav>
      </div>
    </div>

    <Modal :show="viewingLog !== null" max-width="2xl" @close="closeLog">
      <div v-if="viewingLog" class="p-5">
        <div class="flex items-start justify-between gap-4 mb-4">
          <div>
            <h2 class="text-lg font-semibold text-gray-900">Audit Log Details</h2>
            <p class="text-sm text-gray-500">{{ viewingLog.module }} · {{ viewingLog.record_label ?? '—' }}</p>
          </div>
          <button type="button" @click="closeLog" class="text-gray-400 hover:text-gray-600 text-xl leading-none" aria-label="Close">
            &times;
          </button>
        </div>

        <dl class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm mb-5">
          <div>
            <dt class="text-gray-500">Date / Time</dt>
            <dd class="font-medium text-gray-900">{{ formatDateTime(viewingLog.created_at) }}</dd>
          </div>
          <div>
            <dt class="text-gray-500">Action</dt>
            <dd>
              <span :class="['px-2 py-0.5 rounded text-xs font-semibold capitalize', eventClass(viewingLog.event)]">
                {{ viewingLog.event }}
              </span>
            </dd>
          </div>
          <div>
            <dt class="text-gray-500">User</dt>
            <dd class="font-medium text-gray-900">
              {{ viewingLog.user_name }}<span v-if="viewingLog.user_role" class="text-gray-500 font-normal"> ({{ viewingLog.user_role }})</span>
            </dd>
          </div>
          <div>
            <dt class="text-gray-500">Module</dt>
            <dd class="font-medium text-gray-900">{{ viewingLog.module }}</dd>
          </div>
          <div>
            <dt class="text-gray-500">Record</dt>
            <dd class="font-medium text-gray-900">{{ viewingLog.record_label ?? '—' }}</dd>
          </div>
          <div>
            <dt class="text-gray-500">Record ID</dt>
            <dd class="font-medium text-gray-900">{{ viewingLog.record_id ?? '—' }}</dd>
          </div>
          <div>
            <dt class="text-gray-500">IP Address</dt>
            <dd class="font-medium text-gray-900">{{ viewingLog.ip_address ?? '—' }}</dd>
          </div>
          <div class="col-span-2">
            <dt class="text-gray-500">Page / Request</dt>
            <dd class="font-medium text-gray-900 break-all">{{ viewingLog.url ?? '—' }}</dd>
          </div>
        </dl>

        <h3 class="text-sm font-semibold text-gray-700 mb-2">
          {{ viewingLog.event === 'updated' ? 'Changed fields' : 'Recorded values' }}
          <span class="font-normal text-gray-500">({{ viewingLog.changes.length }})</span>
        </h3>

        <div class="max-h-[50vh] overflow-auto border rounded">
          <table class="min-w-full text-sm border-collapse">
            <thead class="sticky top-0 bg-gray-100">
              <tr class="text-left text-xs font-semibold uppercase text-gray-700">
                <th class="px-3 py-2 border-b w-1/4">Field</th>
                <th class="px-3 py-2 border-b">Original Value</th>
                <th class="px-3 py-2 border-b">New Value</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!viewingLog.changes.length">
                <td colspan="3" class="px-3 py-6 text-center text-gray-500">No field details were recorded.</td>
              </tr>
              <tr v-for="change in viewingLog.changes" :key="change.field" class="align-top border-b last:border-b-0">
                <td class="px-3 py-2 font-medium text-gray-700">{{ fieldLabel(change.field) }}</td>
                <td
                  class="px-3 py-2 break-words"
                  :class="viewingLog.event === 'updated' || viewingLog.event === 'deleted' ? 'bg-red-50 text-red-800' : 'text-gray-400'"
                >
                  {{ displayValue(change.old) }}
                </td>
                <td
                  class="px-3 py-2 break-words"
                  :class="viewingLog.event === 'updated' || viewingLog.event === 'created' ? 'bg-green-50 text-green-800' : 'text-gray-400'"
                >
                  {{ displayValue(change.new) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="flex justify-end mt-5">
          <button type="button" @click="closeLog" class="px-4 py-2 rounded border text-sm hover:bg-gray-100">
            Close
          </button>
        </div>
      </div>
    </Modal>
  </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Modal from '@/Components/Modal.vue'
import { useAuditLogs } from '@/Composables/auditLogs/useAuditLogs'

const {
  logs,
  modules,
  startDate,
  endDate,
  event,
  module,
  search,
  loading,
  applyFilters,
  showToday,
  resetFilters,
  goToPage,
  pageLinks,
  rangeLabel,
  changeSummary,
  viewingLog,
  openLog,
  closeLog,
  fieldLabel,
  displayValue,
  formatDateTime,
  eventClass,
} = useAuditLogs()
</script>
