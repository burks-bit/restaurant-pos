<template>
  <AuthenticatedLayout>
    <div class="container">
      <div class="bg-gray-50">

        <h1 class="text-2xl font-semibold mb-4 text-gray-900">
          Inventory Items
        </h1>

        <div class="flex flex-wrap gap-4 mb-4 text-sm font-medium text-gray-800">
          <div class="bg-white shadow rounded px-4 py-2 flex-1 text-center">
            Total Items
            <div class="text-xl font-bold">{{ totalItems }}</div>
          </div>
          <div class="bg-white shadow rounded px-4 py-2 flex-1 text-center">
            Total Stock Quantity
            <div class="text-xl font-bold">{{ totalStockQuantity }}</div>
          </div>
          <div class="bg-white shadow rounded px-4 py-2 flex-1 text-center">
            Low Stock Items
            <div class="text-xl font-bold text-red-600">{{ lowStockItems }}</div>
          </div>
        </div>

        <div class="flex flex-wrap gap-2 mb-4 items-end justify-between">
          <div class="flex flex-wrap gap-2 items-end">
            <input
              v-model="search"
              type="text"
              placeholder="Search items…"
              class="border rounded px-3 py-2 text-sm w-64 focus:outline-none focus:ring-1 focus:ring-blue-600 focus:border-blue-600"
            />

            <div class="flex flex-col">
              <label class="text-sm text-gray-600 mb-1">Category</label>
              <select
                v-model="selectedCategory"
                class="border rounded px-3 py-2 text-sm w-48"
              >
                <option value="">All Categories</option>
                <option v-for="cat in categories" :key="cat.id" :value="cat.id">
                  {{ cat.name }}
                </option>
              </select>
            </div>

            <div class="flex flex-col">
              <label class="text-sm text-gray-600 mb-1">Type</label>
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

          <button
            class="flex items-center gap-1 text-sm bg-blue-600 text-white px-3 py-1.5 rounded hover:bg-blue-700"
            @click="openAddItemModal"
          >
            <i class="fa fa-plus"></i> Add Item
          </button>
        </div>

        <div class="bg-white rounded-lg shadow overflow-auto max-h-[60vh]">
          <table class="min-w-full table-auto border-collapse">
            <thead class="sticky top-0 bg-gray-100 z-10">
              <tr class="text-gray-900 text-left">
                <th class="px-2 py-1 border">ID</th>
                <th class="px-2 py-1 border">Name</th>
                <th class="px-2 py-1 border">Type</th>
                <th class="px-2 py-1 border">Category</th>
                <th class="px-2 py-1 border">Unit</th>
                <th class="px-2 py-1 border">Stock</th>
                <th class="px-2 py-1 border">Used Today</th>
                <th class="px-2 py-1 border">Unit Price</th>
                <th class="px-2 py-1 border">Created By</th>
                <th class="px-2 py-1 border">Actions</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="item in filteredItemsWithUsage"
                :key="item.id"
                class="hover:bg-gray-50"
              >
                <td class="px-2 py-1 border">{{ item.id }}</td>
                <td class="px-2 py-1 border">{{ item.name }}</td>
                <td class="px-2 py-1 border">{{ item.item_type_label }}</td>
                <td class="px-2 py-1 border">{{ item.category.name }}</td>
                <td class="px-2 py-1 border">{{ item.unit }}</td>
                <td
                  class="px-2 py-1 border font-semibold"
                  :class="item.current_quantity <= 5 ? 'text-red-600' : 'text-green-600'"
                >
                  {{ item.current_quantity }}
                </td>
                <td class="px-2 py-1 border">{{ item.usedToday || 0 }}</td>
                <td class="px-2 py-1 border">
                  {{ Number(item.unit_price) > 0 ? `₱${Number(item.unit_price).toFixed(2)}` : '-' }}
                </td>
                <td class="px-2 py-1 border">{{ item.creator?.name }}</td>
                <td class="px-2 py-1 border flex gap-2">
                  <button
                    class="flex items-center gap-1 px-2 py-1 text-sm bg-green-600 text-white rounded hover:bg-green-700"
                    @click="openStockIn(item)"
                  >
                    <i class="fa fa-arrow-down"></i> Stock In
                  </button>
                  <button
                    class="flex items-center gap-1 px-2 py-1 text-sm bg-red-600 text-white rounded hover:bg-red-700"
                    @click="openStockOut(item)"
                  >
                    <i class="fa fa-arrow-up"></i> Stock Out
                  </button>
                </td>
              </tr>

              <tr v-if="filteredItemsWithUsage.length === 0">
                <td colspan="10" class="text-center py-6 text-gray-400">
                  No items found
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div
          v-if="showModal"
          class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50"
        >
          <div class="bg-white rounded-lg w-full max-w-md p-6">
            <h2 class="text-xl font-semibold text-gray-900 mb-4">
              {{ mode === 'in' ? 'Stock In' : 'Stock Out' }} - {{ selected.name }}
            </h2>

            <form class="space-y-4" @submit.prevent="submitStock">
              <div>
                <label class="block text-sm font-medium mb-1">Quantity</label>
                <input
                  type="number"
                  v-model="form.quantity"
                  min="0.01"
                  step="0.01"
                  required
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                />
              </div>

              <div v-if="mode === 'in'">
                <label class="block text-sm font-medium mb-1">Unit Price (₱)</label>
                <input
                  type="number"
                  v-model="form.unit_price"
                  min="0"
                  step="0.01"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  placeholder="Optional"
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Note</label>
                <input
                  type="text"
                  v-model="form.note"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  placeholder="Optional"
                />
              </div>

              <div class="flex justify-end gap-2 mt-4">
                <button
                  type="button"
                  class="px-4 py-2 bg-gray-200 rounded hover:bg-gray-300"
                  @click="closeStockModal"
                >
                  Cancel
                </button>

                <button
                  type="submit"
                  :disabled="isSavingStock"
                  class="px-4 py-2 text-white rounded disabled:opacity-50 disabled:cursor-not-allowed"
                  :class="mode === 'in'
                    ? 'bg-green-600 hover:bg-green-700'
                    : 'bg-red-600 hover:bg-red-700'"
                >
                  <span v-if="isSavingStock" class="fa fa-spinner fa-spin mr-1"></span>
                  {{ isSavingStock ? 'Saving…' : 'Save' }}
                </button>
              </div>
            </form>
          </div>
        </div>

        <div
          v-if="showPhysicalCountModal"
          class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50"
        >
          <div class="bg-white rounded-lg w-full max-w-md p-6">
            <h2 class="text-xl font-semibold text-gray-900 mb-1">
              Physical Count - {{ selected.name }}
            </h2>
            <p class="text-sm text-gray-500 mb-4">
              Enter the actual counted quantity from the storage/market today.
            </p>

            <div class="space-y-4">
              <div>
                <label class="block text-sm font-medium mb-1">Actual Count (packs/unit)</label>
                <input
                  type="number"
                  v-model="physicalCountForm.quantity"
                  min="0"
                  step="0.01"
                  required
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  placeholder="e.g. 10 or 2.4"
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Note (optional)</label>
                <input
                  type="text"
                  v-model="physicalCountForm.note"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  placeholder="e.g. counted by Juan"
                />
              </div>

              <div class="flex justify-end gap-2 mt-4">
                <button
                  type="button"
                  class="px-4 py-2 bg-gray-200 rounded hover:bg-gray-300"
                  @click="closePhysicalCountModal"
                >
                  Cancel
                </button>
                <button
                  type="button"
                  class="px-4 py-2 bg-yellow-500 text-white rounded hover:bg-yellow-600"
                  @click="submitPhysicalCount"
                >
                  Save Count
                </button>
              </div>
            </div>
          </div>
        </div>

        <div
          v-if="showAddItemModal"
          class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50"
        >
          <div class="bg-white rounded-lg w-full max-w-md p-6">
            <h2 class="text-xl font-semibold text-gray-900 mb-4 flex items-center gap-2">
              Add New Inventory Item
            </h2>

            <form class="space-y-4" @submit.prevent="submitAddItem">
              <div>
                <label class="block text-sm font-medium mb-1">Name</label>
                <input
                  type="text"
                  v-model="newItem.name"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  required
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Item Type</label>
                <select
                  v-model="newItem.is_dry"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  required
                >
                  <option value="" disabled>Select</option>
                  <option value="0">Wet Ingredient</option>
                  <option value="1">Dry Ingredient</option>
                  <option value="2">Vegetable</option>
                </select>
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Category</label>
                <select
                  v-model="newItem.category_id"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  required
                >
                  <option value="" disabled>Select Category</option>
                  <option v-for="cat in categories" :key="cat.id" :value="cat.id">
                    {{ cat.name }}
                  </option>
                </select>
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Unit</label>
                <input
                  type="text"
                  v-model="newItem.unit"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  required
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Current Quantity</label>
                <input
                  type="number"
                  v-model.number="newItem.current_quantity"
                  min="0"
                  step="0.01"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  required
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Unit Price (₱)</label>
                <input
                  type="number"
                  v-model.number="newItem.unit_price"
                  min="0"
                  step="0.01"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  placeholder="Optional"
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Remarks</label>
                <input
                  type="text"
                  v-model="newItem.remarks"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  placeholder="Optional"
                />
              </div>

              <div>
                <label class="block text-sm font-medium mb-1">Make it orderable on POS?</label>
                <select
                  v-model="newItem.orderable"
                  class="w-full border-gray-300 rounded px-3 py-2 text-sm"
                  required
                >
                  <option value="" disabled>Select Category</option>
                  <option value="0">NO</option>
                  <option value="1">YES</option>
                </select>
              </div>

              <div class="flex justify-end gap-2 mt-4">
                <button
                  type="button"
                  class="px-4 py-2 bg-gray-200 rounded hover:bg-gray-300"
                  @click="closeAddItemModal"
                >
                  Cancel
                </button>

                <button
                  type="submit"
                  :disabled="isSavingItem"
                  class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  <span v-if="isSavingItem" class="fa fa-spinner fa-spin mr-1"></span>
                  {{ isSavingItem ? 'Saving…' : 'Save' }}
                </button>
              </div>
            </form>
          </div>
        </div>

      </div>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { useInventoryItems } from '@/Composables/inventory/useInventoryItems'

const {
  categories,
  search,
  selectedCategory,
  selectedType,
  showModal,
  mode,
  isSavingStock,
  selected,
  form,
  showAddItemModal,
  isSavingItem,
  newItem,
  filteredItemsWithUsage,
  totalItems,
  totalStockQuantity,
  lowStockItems,
  openStockIn,
  openStockOut,
  closeStockModal,
  submitStock,
  openAddItemModal,
  closeAddItemModal,
  submitAddItem,
  showPhysicalCountModal,
  physicalCountForm,
  openPhysicalCount,
  closePhysicalCountModal,
  submitPhysicalCount,
} = useInventoryItems()
</script>

<style scoped>
body {
  font-family: 'Poppins', sans-serif;
}
</style>