<template>
  <AuthenticatedLayout>
    <div class="relative p-4 max-h-screen font-poppins">

      <!-- LOADER -->
      <div v-if="isLoading" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[9999]">
        <div class="bg-white p-8 rounded-xl shadow-xl flex flex-col items-center">
          <div class="w-12 h-12 border-4 border-gray-800 border-t-transparent rounded-full animate-spin mb-4"></div>
          <p class="text-lg font-semibold text-gray-700">Processing Order...</p>
        </div>
      </div>

      <!-- HEADER -->
      <div class="flex flex-col md:flex-row items-center justify-between mb-6 gap-3">
        <div class="flex items-center gap-3">
          <h1 class="text-3xl font-bold text-black-600">POS</h1>
        </div>

        <div class="flex flex-wrap gap-2">
          <button
            @click="refreshList"
            :disabled="loading"
            class="bg-gray-700 text-white px-4 py-2 rounded text-sm hover:bg-gray-800 disabled:bg-gray-300"
          >
            <span v-if="!loading">
              <span class="fa fa-refresh mr-1"></span> Refresh
            </span>
            <span v-else>
              <span class="fa fa-spinner fa-spin mr-1"></span> Refreshing...
            </span>
          </button>

          <button
            @click="showSelectTableModal = true"
            class="bg-gray-800 text-white px-4 py-2 rounded text-sm hover:bg-black"
          >
            <i class="fa fa-table mr-1"></i> Select Table
          </button>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

        <!-- LEFT COLUMN -->
        <div class="bg-white p-5 rounded-xl shadow-lg min-h-[700px]">
          <h2 class="text-xl font-semibold mb-4">Selected Table / Base Dine-in</h2>

          <div v-if="cart.length === 0" class="border rounded-lg p-6 bg-gray-50 text-center">
            <div class="mb-3">
              <span class="fa fa-table text-3xl text-gray-500"></span>
            </div>
            <p class="font-semibold text-gray-700">No table selected yet.</p>
            <p class="text-sm text-gray-500 mt-1 mb-4">Select a table session to begin billing.</p>

            <button
              @click="showSelectTableModal = true"
              class="bg-gray-800 text-white px-4 py-2 rounded hover:bg-black"
            >
              <i class="fa fa-table mr-1"></i> Select Table
            </button>
          </div>

          <div v-else>
            <!-- SELECTED TABLE -->
            <div class="border rounded-xl p-4 mb-4 bg-green-50">
              <div class="flex justify-between items-start gap-4">
                <div>
                  <p class="font-semibold text-xl text-gray-800">
                    {{ cart[0].table?.name }} ({{ cart[0].ref_no }})
                  </p>
                  <p class="text-sm text-gray-600 mt-1">
                    Customer: <span class="font-medium">{{ cart[0].customer_name }}</span>
                  </p>
                  <p class="text-sm text-gray-600">
                    Pax: <span class="font-medium">{{ cart[0].pax }}</span>
                  </p>
                  <p class="text-sm text-gray-600">
                    Payment Status:
                    <span class="font-medium">
                      {{ cart[0].order?.payment_status ?? 'Unpaid / Pending Final Billing' }}
                    </span>
                  </p>
                </div>

                <div class="flex items-center gap-2">
                  <button
                    v-if="canEditPax"
                    type="button"
                    class="inline-flex items-center rounded bg-blue-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-blue-700"
                    @click="openPaxModal"
                  >
                    <i class="fa fa-pencil mr-1" aria-hidden="true"></i>Edit Pax
                  </button>
                  <button
                    type="button"
                    class="inline-flex items-center rounded bg-red-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-red-700"
                    @click="removeFromCart(0)"
                  >
                    <i class="fa fa-trash mr-1" aria-hidden="true"></i>Remove
                  </button>
                </div>
              </div>
            </div>

            <!-- BASE DINE-IN DETAILS -->
            <div class="border rounded-xl p-4">
              <div class="flex items-center justify-between mb-4">
                <h3 class="font-semibold text-gray-800 text-lg">Base Dine-in Details</h3>
                <span class="text-xs bg-blue-100 text-blue-600 px-3 py-1 rounded-full">
                  Frontdoor Posted
                </span>
              </div>

              <!-- PACKAGE MODE -->
              <div v-if="cart[0].is_package" class="border rounded-lg p-3 bg-white">
                <div class="flex justify-between items-start">
                  <div>
                    <p class="font-medium text-gray-800">
                      <i class="fa fa-box text-purple-500 mr-1"></i>
                      {{ cart[0].package_name || 'Package' }}
                    </p>
                    <p class="text-sm text-gray-500 mt-1">
                      ₱{{ Number(cart[0].package_price).toFixed(2) }} · {{ cart[0].package_pax }} pax
                    </p>
                  </div>

                  <div class="font-semibold text-gray-800">
                    ₱{{ Number(cart[0].package_price).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
                  </div>
                </div>
              </div>

              <div v-else-if="cart[0].head_counts?.length === 0" class="text-sm text-gray-500">
                No base dine-in details found.
              </div>

              <div v-else class="space-y-3">
                <div
                  v-for="head in cart[0].head_counts"
                  :key="head.id"
                  class="border rounded-lg p-3 bg-white"
                >
                  <div class="flex justify-between items-start">
                    <div>
                      <p class="font-medium text-gray-800">{{ head.head_rule?.label }}</p>
                      <div class="flex items-center gap-2">
                        <span class="text-sm text-gray-500">₱{{ Number(head.price_snapshot).toFixed(2) }}</span>
                        <span class="text-sm font-medium text-gray-700">×{{ head.qty }}</span>
                      </div>
                    </div>

                    <div class="font-semibold text-gray-800">
                      ₱{{ Number(head.subtotal).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
                    </div>
                  </div>
                </div>
              </div>

              <div class="border-t mt-4 pt-4 flex justify-between text-lg font-bold text-gray-900">
                <span>Base Dine-in Total</span>
                <span class="text-blue-600">₱{{ baseSubtotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- RIGHT COLUMN -->
        <div class="bg-white p-5 rounded-xl shadow-lg min-h-[700px]">
          <div class="flex flex-wrap items-center gap-2 mb-4">
            <h2 class="text-xl font-semibold">Add-ons / Leftovers / Checkout</h2>

            <div v-if="cart.length > 0" class="flex flex-wrap items-center gap-2">
              <button
                @click="openAddonModal"
                class="inline-flex items-center rounded bg-blue-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-blue-700"
              >
                <i class="fa fa-plus-circle mr-1"></i>Select Add-ons
              </button>

              <button
                @click="openLeftoverModal"
                class="inline-flex items-center rounded bg-orange-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-orange-700"
              >
                <i class="fa fa-cutlery mr-1"></i>Post Leftover
              </button>
            </div>
          </div>

          <div v-if="cart.length === 0" class="border rounded-lg p-6 bg-gray-50 text-center text-gray-500">
            Select a table first before posting add-ons, leftovers, and payment.
          </div>

          <div v-else class="space-y-4">

            <!-- ADD-ONS -->
            <div class="border rounded-xl p-3">
              <div class="flex items-center justify-between mb-2">
                <h3 class="font-semibold text-gray-800 text-lg">Add-ons</h3>
                <button
                  @click="openAddonModal"
                  class="text-sm bg-blue-100 text-blue-700 px-3 py-1 rounded hover:bg-blue-200"
                >
                  + Add
                </button>
              </div>

              <div v-if="selectedAddons.length === 0" class="text-sm text-gray-500">
                No add-ons posted yet.
              </div>
              
              <div v-else class="space-y-2">
                <div
                  v-for="(addon, index) in selectedAddons"
                  :key="addon.id ?? `addon-${index}`"
                  class="border rounded-lg p-2"
                >
                  <div class="flex justify-between items-start gap-3">
                    
                    <!-- LEFT -->
                    <div>
                      <p class="font-medium text-gray-800">{{ addon.item_name }}</p>
                      <p class="text-sm text-gray-500 mt-1">
                        ₱{{ Number(addon.unit_price).toFixed(2) }} × {{ addon.quantity }}
                        <span v-if="addon.unit" class="ml-1 text-xs">({{ addon.unit }})</span>
                      </p>
                    </div>

                    <!-- RIGHT -->
                    <div class="text-right space-y-1">
                      <p class="font-semibold text-gray-800">
                        ₱{{ Number(addon.subtotal).toFixed(2) }}
                      </p>

                      <span class="text-xs text-gray-400 block">
                        {{ addon.is_void ? 'Voided' : 'Posted' }}
                      </span>

                      <p
                        v-if="addon.is_void && addon.void_remarks"
                        class="text-xs text-red-500 max-w-[180px] break-words"
                      >
                        Remarks: {{ addon.void_remarks }}
                      </p>

                      <button
                        v-if="!addon.is_void"
                        @click="openVoidAddonModal(addon, index)"
                        class="text-xs px-2 py-1 rounded bg-red-500 text-white hover:bg-red-600 transition"
                      >
                        Void
                      </button>

                      <span
                        v-else
                        class="text-xs px-2 py-1 rounded bg-gray-300 text-gray-700 inline-block"
                      >
                        Voided
                      </span>
                    </div>

                  </div>
                </div>
              </div>

              <div class="border-t mt-3 -mx-3 -mb-3 px-3 py-2 rounded-b-xl bg-blue-50 flex justify-between font-semibold text-gray-900">
                <span>Add-ons Total</span>
                <span>₱{{ addonsTotal.toFixed(2) }}</span>
              </div>
            </div>

            <!-- LEFTOVERS -->
            <div class="border rounded-xl p-3">
              <div class="flex items-center justify-between mb-2">
                <h3 class="font-semibold text-gray-800 text-lg">Leftover Charges</h3>
                <button
                  @click="openLeftoverModal"
                  class="text-sm bg-orange-100 text-orange-700 px-3 py-1 rounded hover:bg-orange-200"
                >
                  + Post
                </button>
              </div>

              <div v-if="leftovers.length === 0" class="text-sm text-gray-500">
                No leftover charges posted yet.
              </div>

              <div v-else class="space-y-2">
                <div
                  v-for="(leftover, index) in leftovers"
                  :key="`leftover-${index}`"
                  class="border rounded-lg p-2"
                >
                  <div class="flex justify-between items-start gap-3">
                    <div>
                      <p class="font-medium text-gray-800">
                        Weight: {{ leftover.weight }}
                      </p>
                      <p class="text-sm text-gray-500 mt-1">
                        Price: ₱{{ Number(leftover.price).toFixed(2) }}
                      </p>
                      <p v-if="leftover.remarks" class="text-xs text-gray-400 mt-1">
                        Remarks: {{ leftover.remarks }}
                      </p>
                    </div>

                    <div class="text-right">
                      <p class="font-semibold text-gray-800">
                        ₱{{ Number(leftover.price).toFixed(2) }}
                      </p>
                      <button
                        class="text-red-600 text-sm mt-1"
                        @click="removeLeftover(index)"
                      >
                        Remove
                      </button>
                    </div>
                  </div>
                </div>
              </div>

              <div class="border-t mt-3 -mx-3 -mb-3 px-3 py-2 rounded-b-xl bg-blue-50 flex justify-between font-semibold text-gray-900">
                <span>Leftover Total</span>
                <span>₱{{ leftoversTotal.toFixed(2) }}</span>
              </div>
            </div>

            <!-- CHECKOUT -->
            <div class="border rounded-xl p-4 bg-gray-50">
              <h3 class="font-semibold text-gray-800 text-lg mb-4">Checkout Details</h3>

              <div
                class="grid gap-2 mb-4"
                :class="is_discount_allowed === 1 ? 'grid-cols-3' : 'grid-cols-2'"
              >
                <div>
                  <label class="block text-xs font-medium text-gray-700 mb-1">
                    Add'l Pax Charge (₱)
                  </label>
                  <input
                    type="number"
                    min="0"
                    step="0.01"
                    v-model.number="additionalPax"
                    class="w-full border rounded px-2 py-2 bg-white"
                    placeholder="0.00"
                  >
                </div>

                <div>
                  <label class="block text-xs font-medium text-gray-700 mb-1">
                    Time Extension (₱)
                  </label>
                  <input
                    type="number"
                    min="0"
                    step="0.01"
                    v-model.number="timeExtensionAmount"
                    class="w-full border rounded px-2 py-2 bg-white"
                    placeholder="0.00"
                  >
                </div>

                <div v-if="is_discount_allowed === 1">
                  <label class="block text-xs font-medium text-gray-700 mb-1">
                    SC/PWD Pax
                  </label>
                  <input
                    type="number"
                    min="0"
                    :max="totalPax"
                    step="1"
                    v-model.number="seniorPax"
                    @change="handleSeniorPWDChange"
                    :disabled="voucherApplied"
                    class="w-full border rounded px-2 py-2 bg-white"
                    placeholder="0"
                  >
                </div>
              </div>

              <div class="mb-4">
                <div class="flex gap-2">
                  <input
                    v-model="voucherCode"
                    class="flex-1 border rounded px-3 py-2 bg-white"
                    placeholder="Voucher Code"
                    :disabled="isSeniorOrPWD"
                  >
                  <button
                    @click="applyVoucher"
                    :disabled="isSeniorOrPWD"
                    class="bg-gray-800 text-white px-3 py-2 rounded"
                  >
                    Apply
                    <span class="fa fa-arrow-circle-right ml-1"></span>
                  </button>
                </div>
                <p v-if="voucherError" class="text-red-600 text-sm mt-1">{{ voucherError }}</p>
                <p v-if="voucherSuccess" class="text-green-600 text-sm mt-1">{{ voucherSuccess }}</p>
              </div>

              <div class="space-y-2 mb-4">
                <div class="flex justify-between">
                  <span>Base Dine-in</span>
                  <span>₱{{ baseSubtotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                </div>

                <div class="flex justify-between">
                  <span>Add-ons</span>
                  <span>₱{{ addonsTotal.toFixed(2) }}</span>
                </div>

                <div class="flex justify-between">
                  <span>Leftovers</span>
                  <span>₱{{ leftoversTotal.toFixed(2) }}</span>
                </div>

                <div v-if="additionalPaxAmount > 0" class="flex justify-between">
                  <span>Additional Pax Charge</span>
                  <span>₱{{ additionalPaxAmount.toFixed(2) }}</span>
                </div>

                <div v-if="timeExtensionCharge > 0" class="flex justify-between">
                  <span>Time Extension</span>
                  <span>₱{{ timeExtensionCharge.toFixed(2) }}</span>
                </div>
                
                <div v-if="appliedReservationFee > 0" class="flex justify-between text-green-600">
                  <span>Reservation Fee (applied)</span>
                  <span>-₱{{ Number(appliedReservationFee).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                </div>

                <div v-if="refundAmount > 0" class="flex justify-between text-red-600 font-semibold">
                  <span>Refund (cash)</span>
                  <span>₱{{ Number(refundAmount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                </div>

                <div class="flex justify-between">
                  <span>Subtotal Before Discount</span>
                  <span>₱{{ subtotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                </div>

                <div v-if="discountAmount > 0" class="flex justify-between text-green-600">
                  <span>
                    Discount
                    <span v-if="appliedDiscountType === 'senior' && seniorCount > 0">({{ seniorCount }} Senior/PWD)</span>
                    <span v-else-if="voucherApplied">(Voucher)</span>
                  </span>
                  <span>-₱{{ discountAmount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                </div>

                <div class="flex justify-between text-xl font-bold border-t pt-3">
                  <span>Total</span>
                  <span>₱{{ totalPrice.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                </div>
              </div>

              <div class="space-y-3">
                <div
                  v-for="(line, index) in paymentLines"
                  :key="index"
                  class="rounded-lg border p-3 bg-gray-50 space-y-3"
                >
                  <div class="flex items-center justify-between">
                    <div class="text-sm font-semibold text-gray-700">
                      Payment #{{ index + 1 }}
                    </div>

                    <button
                      v-if="paymentLines.length > 1"
                      type="button"
                      @click="removePaymentLine(index)"
                      class="text-red-600 text-sm hover:underline"
                    >
                      Remove
                    </button>
                  </div>

                  <select
                    v-model="line.payment_method_id"
                    class="w-full border rounded px-3 py-2 bg-white"
                  >
                    <option value="" disabled>Select payment method</option>
                    <option
                      v-for="method in activePaymentMethods"
                      :key="method.id"
                      :value="method.id"
                    >
                      {{ method.name }}
                    </option>
                  </select>

                  <input
                    type="number"
                    step="0.01"
                    min="0"
                    v-model="line.amount"
                    class="w-full border rounded px-3 py-2 bg-white"
                    placeholder="Amount"
                  >

                  <input
                    v-if="lineRequiresReference(line)"
                    type="text"
                    v-model="line.reference_no"
                    class="w-full border rounded px-3 py-2 bg-white"
                    placeholder="Reference No."
                  >

                  <input
                    type="text"
                    v-model="line.remarks"
                    class="w-full border rounded px-3 py-2 bg-white"
                    placeholder="Remarks (optional)"
                  >
                </div>

                <button
                  type="button"
                  @click="addPaymentLine"
                  class="w-full border border-dashed border-gray-400 text-gray-700 px-4 py-2 rounded hover:bg-gray-50"
                >
                  + Add Payment Method
                </button>

                <div class="rounded-lg border bg-white p-3 text-sm space-y-1">
                  <div class="flex justify-between">
                    <span>Total Due</span>
                    <span>₱{{ Number(totalPrice).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                  </div>
                  <div class="flex justify-between">
                    <span>Total Paid</span>
                    <span>₱{{ Number(totalPaid).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                  </div>
                  <div class="flex justify-between">
                    <span>Remaining</span>
                    <span :class="Number(remainingBalance) > 0 ? 'text-red-600' : 'text-green-600'">
                      ₱{{ Number(remainingBalance).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
                    </span>
                  </div>
                  <div v-if="Number(changeAmount) > 0" class="flex justify-between text-green-600 font-medium">
                    <span>Change</span>
                    <span>₱{{ Number(changeAmount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</span>
                  </div>
                </div>

                <button
                  @click="checkoutSelectedTable"
                  :disabled="isSavingHeads || isLoading"
                  class="w-full bg-gray-800 text-white px-4 py-3 rounded hover:bg-black disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  <i class="fa fa-check-circle mr-1" aria-hidden="true"></i> Checkout
                </button>
              </div>

            </div>
          </div>
        </div>
      </div>

      <!-- EDIT PAX MODAL -->
      <div
        v-if="showPaxModal"
        class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4"
      >
        <div class="bg-white rounded-lg w-full max-w-md p-6">
          <div class="flex justify-between items-center mb-4">
            <h2 class="text-xl font-semibold">Edit Pax</h2>
            <button
              type="button"
              class="text-gray-500 hover:text-black"
              :disabled="isSavingHeads"
              @click="closePaxModal"
            >
              <i class="fa fa-times" aria-hidden="true"></i>
            </button>
          </div>

          <div class="space-y-3">
            <div
              v-for="head in paxDraft"
              :key="head.id"
              class="border rounded-lg p-3"
            >
              <div class="flex justify-between items-start gap-3">
                <div>
                  <p class="font-medium text-gray-800">{{ head.label }}</p>
                  <p class="text-sm text-gray-500">
                    ₱{{ Number(head.price_snapshot).toFixed(2) }}
                  </p>
                </div>

                <div class="flex items-center gap-2">
                  <input
                    v-model.number="head.qty"
                    type="number"
                    min="0"
                    step="1"
                    class="w-20 border rounded px-2 py-1 text-sm"
                    :disabled="isSavingHeads"
                    @input="updatePaxDraftQty(head)"
                  >
                  <span class="font-semibold text-gray-800">
                    ₱{{ (Number(head.qty || 0) * Number(head.price_snapshot || 0)).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
                  </span>
                </div>
              </div>
            </div>

            <div class="border-t pt-3 flex justify-between text-sm">
              <span class="text-gray-600">Total pax: <strong>{{ paxDraftTotalPax }}</strong></span>
              <span class="text-gray-800 font-semibold">
                Base: ₱{{ Number(paxDraftBaseSubtotal).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}
              </span>
            </div>

            <p v-if="paxError" class="text-red-600 text-sm">{{ paxError }}</p>
          </div>

          <div class="flex justify-end gap-2 mt-6">
            <button
              type="button"
              class="px-4 py-2 bg-gray-300 rounded disabled:opacity-50"
              :disabled="isSavingHeads"
              @click="closePaxModal"
            >
              Cancel
            </button>
            <button
              type="button"
              class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 disabled:opacity-50"
              :disabled="isSavingHeads"
              @click="savePaxModal"
            >
              <span v-if="isSavingHeads">
                <i class="fa fa-spinner fa-spin mr-1" aria-hidden="true"></i>Saving...
              </span>
              <span v-else>Update Pax</span>
            </button>
          </div>
        </div>
      </div>

      <!-- PRINT RECEIPT MODAL -->
      <div v-if="showPrintModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
        <div class="bg-white rounded-lg w-full max-w-md p-6">
          <h2 class="text-xl font-semibold mb-4">Order Successfully Placed 🎉</h2>
          <p class="mb-4">Order No: <strong>{{ lastOrderNo }}</strong></p>
          <div class="flex justify-end gap-2">
            <button class="px-4 py-2 bg-gray-300 rounded" @click="showPrintModal = false">Close</button>
            <button class="px-4 py-2 bg-blue-600 text-white rounded" @click="printReceipt">Print Receipt</button>
          </div>
        </div>
      </div>

      <!-- MANAGER MODAL -->
      <div
        v-if="showManagerDiscountModal"
        class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50"
      >
        <div class="bg-white rounded-lg w-full max-w-md p-6">
          <h2 class="text-xl font-semibold mb-4">Manager Approval</h2>

          <div
            v-for="manager in managers"
            :key="manager.id"
            class="border-b"
          >
            <div
              class="p-2 cursor-pointer hover:bg-gray-100"
              @click="selectedManager = manager"
            >
              {{ manager.name }}
            </div>

            <div v-if="selectedManager?.id === manager.id" class="p-3 bg-gray-50">
              <input
                type="password"
                v-model="managerPassword"
                class="w-full border rounded px-3 py-2"
                placeholder="Enter Password"
              >
              <p v-if="passwordError" class="text-red-600 text-sm mt-1">
                {{ passwordError }}
              </p>
            </div>
          </div>

          <div class="flex justify-end gap-2 mt-4">
            <button
              @click="closeManagerModal"
              class="px-4 py-2 bg-gray-300 rounded"
            >
              Cancel
            </button>

            <button
              @click="useManagerAccount"
              class="px-4 py-2 bg-blue-600 text-white rounded"
            >
              Approve
            </button>
          </div>
        </div>
      </div>

      <!-- SELECT TABLE MODAL -->
      <div v-if="showSelectTableModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-lg w-full max-w-2xl p-6 max-h-[85vh] overflow-y-auto">
          <div class="flex justify-between items-center mb-4">
            <h2 class="text-xl font-semibold">Select Table Session</h2>
            <button @click="showSelectTableModal = false" class="text-gray-500 hover:text-black">
              <i class="fa fa-times"></i>
            </button>
          </div>

          <div class="mt-1 pb-2">
            <input
              v-model="search"
              type="text"
              placeholder="Search table or ref no..."
              class="w-full md:w-100 border rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-blue-600 focus:border-blue-600"
            />
          </div>

          <div v-if="filteredTableSessions.length === 0" class="text-gray-500">
            No available open table sessions.
          </div>

          <div v-else class="space-y-3">

            

            <div
              v-for="session in filteredTableSessions"
              :key="`modal-table-${session.id}`"
              class="border rounded-lg p-4 hover:bg-gray-50"
            >
              <div class="flex justify-between items-start">
                <div>
                  <p class="font-semibold">{{ session.table?.name }} - {{ session.ref_no }} ({{ session.customer_name }})</p>
                  <p class="text-sm text-gray-500">{{ session.pax }} pax | Base Dining: ₱{{ getSessionBaseTotal(session).toFixed(2) }}</p>
                  
                </div>

                <button
                  @click="selectTable(session); showSelectTableModal = false"
                  class="bg-gray-800 text-white px-3 py-2 rounded text-sm hover:bg-black"
                >
                  Use This Table
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- REVISED ADD-ON MODAL -->
      <div v-if="showAddonModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-lg w-full max-w-5xl p-6 max-h-[90vh] overflow-hidden flex flex-col">
          <div class="flex justify-between items-center mb-4">
            <h2 class="text-xl font-semibold">Select Add-ons</h2>
            <button @click="closeAddonModal" class="text-gray-500 hover:text-black">
              <i class="fa fa-times"></i>
            </button>
          </div>

          <!-- SEARCH -->
          <div class="mb-4">
            <input
              v-model="addonSearch"
              type="text"
              class="w-full border rounded px-3 py-2"
              placeholder="Search item name..."
            >
          </div>

          <!-- TABLE -->
          <div class="border rounded-lg overflow-hidden flex-1 min-h-0">
            <div class="overflow-auto max-h-[55vh]">
              <table class="min-w-full text-sm">
                <thead class="bg-gray-100 sticky top-0 z-10">
                  <tr class="text-left text-gray-700">
                    <th class="px-3 py-3 border-b w-[60px]">Select</th>
                    <th class="px-3 py-3 border-b">Item Name</th>
                    <th class="px-3 py-3 border-b w-[160px]">Price</th>
                    <th class="px-3 py-3 border-b w-[120px]">Qty</th>
                    <th class="px-3 py-3 border-b w-[160px]">Subtotal</th>
                  </tr>
                </thead>

                <tbody>
                  <tr v-if="filteredAddonItems.length === 0">
                    <td colspan="5" class="px-3 py-6 text-center text-gray-500">
                      No matching items found.
                    </td>
                  </tr>

                  <tr
                    v-for="item in filteredAddonItems"
                    :key="item.id"
                    class="hover:bg-gray-50"
                  >
                    <td class="px-3 py-3 border-b">
                      <input
                        type="checkbox"
                        :checked="isAddonSelected(item.id)"
                        @change="toggleAddonSelection(item)"
                      >
                    </td>

                    <td class="px-3 py-3 border-b">
                      {{ item.name }}
                    </td>

                    <td class="px-3 py-3 border-b">
                      ₱{{ Number(item.unit_price ?? item.price ?? 0).toFixed(2) }}
                    </td>

                    <td class="px-3 py-3 border-b">
                      <input
                        type="number"
                        min="1"
                        class="w-20 border rounded px-2 py-1"
                        :disabled="!isAddonSelected(item.id)"
                        :value="getAddonSelectedQty(item.id)"
                        @input="updateAddonSelectedQty(item.id, $event.target.value)"
                      >
                    </td>

                    <td class="px-3 py-3 border-b">
                      ₱{{ getAddonSelectedSubtotal(item).toFixed(2) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- FOOTER -->
          <div class="mt-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div class="text-sm text-gray-600">
              Selected:
              <strong>{{ addonSelectedItems.length }}</strong>
              item(s)
              |
              Total:
              <strong>₱{{ addonSelectedTotal.toFixed(2) }}</strong>
            </div>

            <div class="flex justify-end gap-2">
              <button @click="closeAddonModal" class="px-4 py-2 bg-gray-300 rounded">
                Cancel
              </button>
              <button @click="addSelectedAddonsToCart" class="px-4 py-2 bg-blue-600 text-white rounded">
                Add Selected Add-ons
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- LEFTOVER MODAL -->
      <div v-if="showLeftoverModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
        <div class="bg-white rounded-lg w-full max-w-lg p-6">
          <div class="flex justify-between items-center mb-4">
            <h2 class="text-xl font-semibold">Post Leftover Charge</h2>
            <button @click="closeLeftoverModal" class="text-gray-500 hover:text-black">
              <i class="fa fa-times"></i>
            </button>
          </div>

          <div class="space-y-4">

            <div>
              <label class="block text-sm font-medium mb-1">Weight</label>
              <input v-model="leftoverForm.weight" type="text" class="w-full border rounded px-3 py-2" placeholder="e.g. 250 grams or 0.25 kg">
            </div>

            <div>
              <label class="block text-sm font-medium mb-1">Price</label>
              <input v-model.number="leftoverForm.price" type="number" min="0" step="0.01" class="w-full border rounded px-3 py-2">
            </div>

            <div>
              <label class="block text-sm font-medium mb-1">Remarks</label>
              <textarea
                v-model="leftoverForm.remarks"
                class="w-full border rounded px-3 py-2"
                rows="3"
                placeholder="Reason / remarks"
              ></textarea>
            </div>

            <div class="bg-gray-50 rounded p-3 text-sm">
              Subtotal: <strong>₱{{ leftoverPreviewTotal.toFixed(2) }}</strong>
            </div>
          </div>

          <div class="flex justify-end gap-2 mt-6">
            <button @click="closeLeftoverModal" class="px-4 py-2 bg-gray-300 rounded">Cancel</button>
            <button @click="addLeftoverToCart" class="px-4 py-2 bg-orange-600 text-white rounded">Post Leftover</button>
          </div>
        </div>
      </div>

      <!-- VOID ADDON MODAL -->
      <div
        v-if="showVoidAddonModal"
        class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4"
      >
        <div class="bg-white rounded-lg w-full max-w-md p-6">
          <div class="flex justify-between items-center mb-4">
            <h2 class="text-xl font-semibold">Void Add-on</h2>
            <button @click="closeVoidAddonModal" class="text-gray-500 hover:text-black">
              <i class="fa fa-times"></i>
            </button>
          </div>

          <div class="space-y-4">
            <div class="bg-gray-50 border rounded p-3">
              <p class="font-medium text-gray-800">
                {{ selectedVoidAddon?.item_name }}
              </p>
              <p class="text-sm text-gray-500 mt-1">
                ₱{{ Number(selectedVoidAddon?.unit_price ?? 0).toFixed(2) }}
                × {{ selectedVoidAddon?.quantity ?? 0 }}
              </p>
            </div>

            <div>
              <label class="block text-sm font-medium mb-1">
                Void Quantity <span class="text-red-600">*</span>
              </label>
              <input
                v-model.number="voidAddonQuantity"
                type="number"
                min="1"
                :max="selectedVoidAddon?.quantity ?? 1"
                class="w-full border rounded px-3 py-2"
              >
              <p class="text-xs text-gray-500 mt-1">
                Max: {{ selectedVoidAddon?.quantity ?? 0 }}
              </p>
            </div>

            <div>
              <label class="block text-sm font-medium mb-1">
                Remarks <span class="text-red-600">*</span>
              </label>
              <textarea
                v-model="voidAddonRemarks"
                rows="4"
                class="w-full border rounded px-3 py-2"
                placeholder="Enter reason for voiding this add-on"
              ></textarea>
              <p v-if="voidAddonError" class="text-red-600 text-sm mt-1">
                {{ voidAddonError }}
              </p>
            </div>
          </div>

          <div class="flex justify-end gap-2 mt-6">
            <button
              @click="closeVoidAddonModal"
              class="px-4 py-2 bg-gray-300 rounded"
            >
              Cancel
            </button>
            <button
              @click="voidAddon"
              class="px-4 py-2 bg-red-600 text-white rounded hover:bg-red-700"
            >
              Confirm Void
            </button>
          </div>
        </div>
      </div>

      <!-- TOAST -->
      <div v-if="showToast" class="fixed top-5 right-5 bg-green-600 text-white px-6 py-3 rounded-lg shadow-lg z-50">
        {{ toastMessage }}
      </div>

    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { usePosIndex } from '@/Composables/pos/usePosIndex'

const {
  search,
  
  managers,
  is_discount_allowed,

  cart,

  showPrintModal,
  isSeniorOrPWD,
  seniorPax,
  additionalPax,
  timeExtensionAmount,
  voucherCode,
  voucherApplied,

  showManagerDiscountModal,
  selectedManager,
  managerPassword,
  passwordError,

  paymentLines,
  activePaymentMethods,
  totalPaid,
  totalCashPaid,
  remainingBalance,

  addPaymentLine,
  removePaymentLine,
  getPaymentMethod,
  lineRequiresReference,
  lineIsCash,

  paymentMethod,
  cashAmount,
  isLoading,

  voucherError,
  voucherSuccess,

  toastMessage,
  showToast,

  lastOrderNo,
  loading,

  filteredTableSessions,
  showSelectTableModal,
  showAddonModal,
  showLeftoverModal,
  showVoidAddonModal,

  leftoverForm,
  selectedAddons,
  leftovers,
  selectedVoidAddon,
  voidAddonRemarks,
  voidAddonError,
  voidAddonQuantity,

  filteredAddonItems,
  addonSearch,
  addonSelectedItems,

  baseSubtotal,
  addonsTotal,
  leftoversTotal,
  subtotal,
  discountAmount,
  totalPrice,
  billBeforeFee,
  appliedReservationFee,
  refundAmount,
  changeAmount,
  sessionPax,
  totalPax,
  additionalPaxAmount,
  timeExtensionCharge,
  seniorCount,

  leftoverPreviewTotal,
  addonSelectedTotal,

  refreshList,
  isSavingHeads,
  showPaxModal,
  paxDraft,
  paxError,
  canEditPax,
  paxDraftTotalPax,
  paxDraftBaseSubtotal,
  openPaxModal,
  closePaxModal,
  updatePaxDraftQty,
  savePaxModal,
  selectTable,
  removeFromCart,
  removeAddon,
  removeLeftover,
  openAddonModal,
  closeAddonModal,
  openLeftoverModal,
  closeLeftoverModal,
  openVoidAddonModal,
  closeVoidAddonModal,
  voidAddon,

  toggleAddonSelection,
  isAddonSelected,
  getAddonSelectedQty,
  updateAddonSelectedQty,
  getAddonSelectedSubtotal,
  addSelectedAddonsToCart,

  addLeftoverToCart,

  handleSeniorPWDChange,
  applyVoucher,
  useManagerAccount,
  closeManagerModal,

  checkoutSelectedTable,

  printReceipt,
  getSessionBaseTotal,
  reservationFee,
} = usePosIndex()
</script>