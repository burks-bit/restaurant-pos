<template>
  <AuthenticatedLayout>
    <div class="container">
      <div class="p-1 bg-gray-50">

        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
          <h1 class="text-2xl font-semibold text-gray-900">
            {{ activeView === 'weekly' ? 'Weekly Inventory Summary' : 'Daily Inventory Sheet' }}
          </h1>

          <div class="flex flex-wrap items-center gap-2">
            <template v-if="activeView === 'daily'">
              <label class="text-sm font-medium text-gray-600">Inventory Date</label>
              <input
                type="date"
                v-model="selectedDate"
                @change="reloadForDate"
                class="border rounded px-3 py-2 text-sm"
              />
            </template>

            <template v-else>
              <button
                type="button"
                @click="shiftWeek(-7)"
                class="px-3 py-2 border rounded text-sm hover:bg-gray-100"
              >
                &laquo; Prev
              </button>
              <label class="text-sm font-medium text-gray-600">Week of</label>
              <input
                type="date"
                v-model="selectedWeek"
                @change="reloadForWeek"
                class="border rounded px-3 py-2 text-sm"
              />
              <button
                type="button"
                @click="shiftWeek(7)"
                class="px-3 py-2 border rounded text-sm hover:bg-gray-100"
              >
                Next &raquo;
              </button>
              <span class="text-sm text-gray-600 whitespace-nowrap">
                {{ weekRangeLabel }}
              </span>
            </template>

            <button
              @click="generatePdfReport"
              class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 text-sm flex items-center gap-2"
            >
              <span class="fa fa-print"></span>
              Generate PDF Report
            </button>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-3 mb-4">
          <button
            type="button"
            @click="activeView = 'daily'"
            class="px-4 py-2 rounded text-sm font-medium border"
            :class="activeView === 'daily'
              ? 'bg-blue-600 text-white border-blue-600'
              : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
          >
            Daily Sheet
          </button>
          <button
            type="button"
            @click="activeView = 'weekly'"
            class="px-4 py-2 rounded text-sm font-medium border"
            :class="activeView === 'weekly'
              ? 'bg-blue-600 text-white border-blue-600'
              : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
          >
            Weekly Summary
          </button>

          <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-800 ml-auto">
            <span>Total Items: <strong>{{ totalItems }}</strong></span>
            <span>Total Stock Quantity: <strong>{{ totalStockQuantity }}</strong></span>
            <span>Low Stock Items: <strong class="text-red-600">{{ lowStockItems }}</strong></span>
          </div>
        </div>

        <div class="flex flex-wrap gap-3 mb-4 items-end">
          <input
            v-model="search"
            type="text"
            placeholder="Search items..."
            class="border rounded px-3 py-2 text-sm w-64"
          />

          <div class="flex flex-col">
            <label class="text-sm">Category</label>
            <select
              v-model="selectedCategory"
              class="border rounded px-3 py-2 text-sm w-44"
            >
              <option value="">All Categories</option>
              <option
                v-for="cat in categories"
                :key="cat.id"
                :value="cat.id"
              >
                {{ cat.name }}
              </option>
            </select>
          </div>

          <div class="flex flex-col">
            <label class="text-sm">Type</label>
            <select
              v-model="selectedType"
              class="border rounded px-3 py-2 text-sm w-40"
            >
              <option value="">All Types</option>
              <option value="0">Wet</option>
              <option value="1">Dry</option>
              <option value="2">Vegetable</option>
            </select>
          </div>
        </div>

        <div
          v-if="activeView === 'daily'"
          class="bg-white rounded-lg shadow overflow-x-auto overflow-y-auto max-h-[60vh]"
        >
          <table class="min-w-full w-max table-auto border-collapse text-sm">
            <thead class="sticky top-0 bg-gray-100 z-10">
              <tr class="text-left text-xs font-semibold uppercase text-gray-700 whitespace-nowrap">
                <th class="px-2 py-2 border">Item Name</th>
                <th class="px-2 py-2 border">Type</th>
                <th class="px-2 py-2 border">Unit</th>
                <th class="px-2 py-2 border text-yellow-600">Actual Count (AM)</th>
                <th class="px-2 py-2 border text-green-600">Stock In (AM)</th>
                <th class="px-2 py-2 border text-red-600">Out (AM)</th>
                <th class="px-2 py-2 border text-yellow-700">Total Count (AM)</th>
                <th class="px-2 py-2 border text-red-600">Out (PM)</th>
                <th class="px-2 py-2 border text-green-600">Stock In (PM)</th>
                <th class="px-2 py-2 border text-blue-600">Final Count (PM)</th>
                <th
                  class="px-2 py-2 border"
                  title="When saved, this physical count becomes the next day's Actual Count (AM) and updates current stock."
                >
                  Actual Final Count
                </th>
                <th class="px-2 py-2 border">Remarks</th>
                <th class="px-2 py-2 border">Action</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="item in filteredItems"
                :key="item.id"
                class="hover:bg-gray-50"
              >
                <td class="px-2 py-2 border font-medium whitespace-nowrap">
                  {{ item.name }}
                </td>

                <td class="px-2 py-2 border whitespace-nowrap">
                  {{ item.item_type_label }}
                </td>

                <td class="px-2 py-2 border">
                  {{ item.unit }}
                </td>

                <td class="px-2 py-2 border text-yellow-600 font-semibold">
                  {{ formatQty(item.actual_count_am) }}
                </td>

                <td class="px-2 py-2 border text-green-600 font-semibold">
                  {{ formatQty(item.stock_in_am) }}
                </td>

                <td class="px-2 py-2 border text-red-600 font-semibold">
                  {{ formatQty(item.out_am) }}
                </td>

                <td class="px-2 py-2 border text-yellow-700 font-semibold">
                  {{ formatQty(item.total_count_am) }}
                </td>

                <td class="px-2 py-2 border text-red-600 font-semibold">
                  {{ formatQty(item.out_pm) }}
                </td>

                <td class="px-2 py-2 border text-green-600 font-semibold">
                  {{ formatQty(item.stock_in_pm) }}
                </td>

                <td class="px-2 py-2 border text-blue-600 font-semibold">
                  {{ formatQty(item.final_count_pm) }}
                </td>

                <td class="px-2 py-2 border">
                  <input
                    type="number"
                    v-model="drafts[item.id].actual_final_count"
                    min="0"
                    step="0.01"
                    placeholder="0.00"
                    class="w-24 border-gray-300 rounded px-2 py-1 text-sm"
                  />
                </td>

                <td class="px-2 py-2 border">
                  <input
                    type="text"
                    v-model="drafts[item.id].remarks"
                    placeholder="Remarks"
                    class="w-44 border-gray-300 rounded px-2 py-1 text-sm"
                  />
                </td>

                <td class="px-2 py-2 border">
                  <button
                    type="button"
                    @click="saveDailyRecord(item)"
                    :disabled="savingIds[item.id]"
                    class="px-3 py-1 text-sm bg-blue-600 text-white rounded hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed whitespace-nowrap"
                  >
                    <span
                      v-if="savingIds[item.id]"
                      class="fa fa-spinner fa-spin mr-1"
                    ></span>
                    {{ savingIds[item.id] ? 'Saving…' : 'Save' }}
                  </button>
                </td>
              </tr>

              <tr v-if="filteredItems.length === 0">
                <td colspan="13" class="text-center py-6 text-gray-400">
                  No records found
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div
          v-else
          class="bg-white rounded-lg shadow overflow-x-auto overflow-y-auto max-h-[60vh]"
        >
          <table class="min-w-full w-max table-auto border-collapse text-sm">
            <thead class="sticky top-0 bg-gray-100 z-10">
              <tr class="text-left text-xs font-semibold uppercase text-gray-700 whitespace-nowrap">
                <th class="px-2 py-2 border">Item Name</th>
                <th class="px-2 py-2 border">Type</th>
                <th class="px-2 py-2 border">Unit</th>
                <th class="px-2 py-2 border text-yellow-600">Opening Count</th>
                <th class="px-2 py-2 border text-green-600">Total Stock In</th>
                <th class="px-2 py-2 border text-red-600">Total Stock Out</th>
                <th class="px-2 py-2 border text-blue-600">Computed Final Count</th>
                <th class="px-2 py-2 border">Actual Final Count</th>
                <th class="px-2 py-2 border">Variance</th>
                <th class="px-2 py-2 border">Remarks</th>
              </tr>
            </thead>

            <tbody>
              <tr
                v-for="item in filteredWeeklyItems"
                :key="item.id"
                class="hover:bg-gray-50"
              >
                <td class="px-2 py-2 border font-medium whitespace-nowrap">
                  {{ item.name }}
                </td>

                <td class="px-2 py-2 border whitespace-nowrap">
                  {{ item.item_type_label }}
                </td>

                <td class="px-2 py-2 border">
                  {{ item.unit }}
                </td>

                <td class="px-2 py-2 border text-yellow-600 font-semibold">
                  {{ formatQty(item.opening_count) }}
                </td>

                <td class="px-2 py-2 border text-green-600 font-semibold">
                  {{ formatQty(item.total_stock_in) }}
                </td>

                <td class="px-2 py-2 border text-red-600 font-semibold">
                  {{ formatQty(item.total_stock_out) }}
                </td>

                <td class="px-2 py-2 border text-blue-600 font-semibold">
                  {{ formatQty(item.computed_final_count) }}
                </td>

                <td class="px-2 py-2 border">
                  <template
                    v-if="item.actual_final_count !== null && item.actual_final_count !== undefined"
                  >
                    {{ formatQty(item.actual_final_count) }}
                    <div class="text-xs text-gray-500">
                      {{ formatShortDate(item.actual_final_date) }}
                    </div>
                  </template>
                  <span v-else class="text-gray-400">-</span>
                </td>

                <td
                  class="px-2 py-2 border font-semibold"
                  :class="varianceClass(item.variance)"
                >
                  {{ formatVariance(item.variance) }}
                </td>

                <td class="px-2 py-2 border">
                  {{ item.weekly_remarks || '-' }}
                </td>
              </tr>

              <tr v-if="filteredWeeklyItems.length === 0">
                <td colspan="10" class="text-center py-6 text-gray-400">
                  No records found
                </td>
              </tr>
            </tbody>
          </table>
        </div>

      </div>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { useInventorySummary } from '@/Composables/inventory/useInventorySummary'

const {
  categories,
  selectedCategory,
  selectedType,
  selectedDate,
  selectedWeek,
  activeView,
  search,
  filteredItems,
  filteredWeeklyItems,
  drafts,
  savingIds,
  totalItems,
  totalStockQuantity,
  lowStockItems,
  weekRangeLabel,
  reloadForDate,
  reloadForWeek,
  shiftWeek,
  saveDailyRecord,
  generatePdfReport,
} = useInventorySummary()

const formatQty = (value) => Number(value || 0).toFixed(2)

const formatVariance = (value) => {
  if (value === null || value === undefined) return '-'
  const number = Number(value)
  return `${number > 0 ? '+' : ''}${number.toFixed(2)}`
}

const varianceClass = (value) => {
  if (value === null || value === undefined) return 'text-gray-400'
  const number = Number(value)
  if (number < 0) return 'text-red-600'
  if (number > 0) return 'text-green-700'
  return 'text-gray-700'
}

const formatShortDate = (value) => {
  if (!value) return ''
  return new Date(`${value}T00:00:00`).toLocaleDateString('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  })
}
</script>
