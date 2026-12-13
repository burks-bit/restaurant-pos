import { ref, computed, onMounted, onUnmounted } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import useRolePrefix from '@/Composables/useRolePrefix'

export function usePosIndex() {
  const { prefix } = useRolePrefix()
  const page = usePage()

  const table_sessions = ref((page.props.table_sessions ?? []).map(normalizeHeadCounts))
  const managers = ref(page.props.managers ?? [])
  const orderable_items = ref(page.props.orderable_items ?? [])
  const payment_methods = ref(page.props.payment_methods ?? [])
  const head_prices = ref(page.props.head_prices ?? [])
  const is_discount_allowed = ref(Number(page.props.is_discount_allowed ?? 0))
  const cart = ref([])

  const showPrintModal = ref(false)
  const isSeniorOrPWD = ref(false)
  const seniorPax = ref(0)
  const additionalPax = ref(0)
  const timeExtensionAmount = ref(0)
  const voucherCode = ref('')
  const voucherApplied = ref(false)
  const voucherDiscount = ref(null)

  const managerApprovedDiscount = ref(false)
  const appliedDiscountType = ref(null)
  const approvalType = ref(null)

  const showManagerDiscountModal = ref(false)
  const selectedManager = ref(null)
  const managerPassword = ref('')
  const passwordError = ref('')
  const search = ref('')

  const isLoading = ref(false)

  const voucherError = ref('')
  const voucherSuccess = ref('')

  const toastMessage = ref('')
  const showToast = ref(false)

  const lastOrderNo = ref(null)
  const loading = ref(false)

  const showSelectTableModal = ref(false)
  const showAddonModal = ref(false)
  const showLeftoverModal = ref(false)

  const selectedAddons = ref([])

  const showVoidAddonModal = ref(false)
  const selectedVoidAddon = ref(null)
  const selectedVoidAddonIndex = ref(null)
  const voidAddonRemarks = ref('')
  const voidAddonQuantity = ref(1)
  const voidAddonError = ref('')

  const addonSearch = ref('')
  const addonSelectedItems = ref([])

  const leftovers = ref([])
  const leftoverForm = ref(getDefaultLeftoverForm())

  function getDefaultLeftoverForm() {
    return {
      weight: '',
      price: '',
      remarks: '',
    }
  }

  function normalizeHeadCounts(session) {
    return {
      ...session,
      head_counts: (session.head_counts ?? []).map((head) => ({
        ...head,
        qty: Number(head.qty ?? head.count ?? 0),
        price_snapshot: Number(head.price_snapshot ?? 0),
        subtotal: Number(head.subtotal ?? 0),
      })),
      addons: (session.addons ?? []).map((addon) => ({
        ...addon,
        quantity: Number(addon.quantity ?? 0),
        unit_price: Number(addon.unit_price ?? 0),
        subtotal: Number(addon.subtotal ?? 0),
        is_void: Number(addon.is_void ?? 0),
        void_remarks: addon.void_remarks ?? '',
      })),
      package_price: Number(session.package_price ?? 0),
      package_pax: Number(session.package_pax ?? 0),
      package_name: session.package_name ?? session.package?.name ?? null,
      is_package: !!(session.package_id || Number(session.package_price ?? 0) > 0),
      reservation_fee: Number(
        session.reservation_fee_available ?? session.reservation?.reservation_fee ?? 0
      ),
    }
  }

  const reservationFee = computed(() => {
    if (cart.value.length === 0) return 0
    return Number(cart.value[0].reservation_fee ?? 0)
  })

  const mapSessionAddons = (addons = []) => {
    return addons.map((item) => ({
      id: item.id,
      item_id: item.inventory_item_id,
      item_name: item.item_name,
      quantity: Number(item.quantity ?? 0),
      unit_price: Number(item.unit_price ?? 0),
      subtotal: Number(item.subtotal ?? 0),
      unit: item.unit ?? '',
      is_billed: Number(item.is_billed ?? 0),
      is_void: Number(item.is_void ?? 0),
      void_remarks: item.void_remarks ?? '',
    }))
  }

  const getSessionBaseTotal = (session) => {
    if (session?.is_package) {
      return Number(session.package_price ?? 0)
    }

    return (session.head_counts ?? []).reduce((sum, head) => {
      return sum + Number(head.subtotal || 0)
    }, 0)
  }

  const activePaymentMethods = computed(() => {
    return (payment_methods.value ?? []).filter(method => Number(method.is_active) === 1 && !method.is_refund && method.code !== 'reservation_fee')
  })

  function createPaymentLine() {
    const firstMethod = activePaymentMethods.value[0] ?? null

    return {
      payment_method_id: firstMethod?.id ?? '',
      amount: '',
      reference_no: '',
      remarks: '',
    }
  }

  const paymentLines = ref([createPaymentLine()])

  const selectedPaymentMethodById = (id) => {
    return activePaymentMethods.value.find(
      method => Number(method.id) === Number(id)
    ) ?? null
  }

  const addPaymentLine = () => {
    paymentLines.value.push(createPaymentLine())
  }

  const removePaymentLine = (index) => {
    if (paymentLines.value.length <= 1) {
      paymentLines.value = [createPaymentLine()]
      return
    }

    paymentLines.value.splice(index, 1)
  }

  const resetPayments = () => {
    paymentLines.value = [createPaymentLine()]
  }

  const getPaymentMethod = (line) => {
    return selectedPaymentMethodById(line.payment_method_id)
  }

  const lineRequiresReference = (line) => {
    return Boolean(getPaymentMethod(line)?.requires_reference)
  }

  const lineIsCash = (line) => {
    return Boolean(getPaymentMethod(line)?.is_cash)
  }

  const totalPaid = computed(() => {
    return paymentLines.value.reduce((sum, line) => {
      return sum + Number(line.amount || 0)
    }, 0)
  })

  const totalCashPaid = computed(() => {
    return paymentLines.value.reduce((sum, line) => {
      if (!lineIsCash(line)) return sum
      return sum + Number(line.amount || 0)
    }, 0)
  })

  const remainingBalance = computed(() => {
    return Math.max(0, Number(totalPrice.value || 0) - Number(totalPaid.value || 0))
  })

  const changeAmount = computed(() => {
    const excess = Number(totalPaid.value || 0) - Number(totalPrice.value || 0)

    if (excess <= 0) return 0

    return Math.min(excess, Number(totalCashPaid.value || 0))
  })

  let isRefreshing = false

  const refreshList = async ({ syncCart = true } = {}) => {
    if (isRefreshing) return

    isRefreshing = true

    try {
      loading.value = true
      const response = await axios.get(`/${prefix.value}/pos/table-sessions`)
      table_sessions.value = (response.data.table_sessions ?? response.data).map(normalizeHeadCounts)

      if (syncCart && cart.value.length > 0) {
        const currentSessionId = cart.value[0].id
        const updatedSession = table_sessions.value.find(
          (session) => Number(session.id) === Number(currentSessionId)
        )

        if (updatedSession) {
          cart.value = [updatedSession]
          selectedAddons.value = mapSessionAddons(updatedSession.addons ?? [])
        }
      }
    } catch (error) {
      console.error('Refresh error:', error)
    } finally {
      loading.value = false
      isRefreshing = false
    }
  }

  const isSavingHeads = ref(false)

  const showPaxModal = ref(false)
  const paxDraft = ref([])
  const paxError = ref('')

  const showEditPaxApprovalModal = ref(false)
  const editPaxUsers = ref([])
  const selectedEditPaxApprover = ref(null)
  const editPaxApprovalPassword = ref('')
  const editPaxApprovalError = ref('')
  const editPaxLoadError = ref('')
  const isLoadingEditPaxUsers = ref(false)
  const isVerifyingEditPaxPassword = ref(false)

  const applicableHeadPrices = computed(() => {
    if (!cart.value.length) return []
    const session = cart.value[0]
    return head_prices.value.filter(
      (rule) => !session.pricing_scheme_id || Number(rule.pricing_scheme_id) === Number(session.pricing_scheme_id)
    )
  })

  const baseHeadRules = computed(() => {
    if (!cart.value.length) return []

    const session = cart.value[0]
    const rows = new Map()
    const existingHeads = session.head_counts ?? []

    existingHeads.forEach((head) => {
      const ruleId = Number(head.head_pricing_rule_id ?? head.head_rule?.id)
      if (!ruleId) return

      rows.set(ruleId, {
        id: head.id,
        head_pricing_rule_id: ruleId,
        label: head.head_rule?.label ?? 'Pax',
        price_snapshot: Number(head.price_snapshot || 0),
        qty: Number(head.qty || 0),
        subtotal: Number(head.subtotal || 0),
      })
    })

    applicableHeadPrices.value.forEach((rule) => {
      const ruleId = Number(rule.id)
      if (rows.has(ruleId)) return

      rows.set(ruleId, {
        id: null,
        head_pricing_rule_id: ruleId,
        label: rule.label,
        price_snapshot: Number(rule.price || 0),
        qty: 0,
        subtotal: 0,
      })
    })

    return Array.from(rows.values()).sort(
      (a, b) => a.head_pricing_rule_id - b.head_pricing_rule_id
    )
  })

  const canEditPax = computed(() => {
    if (!cart.value.length) return false
    const session = cart.value[0]
    return !session.is_package
      && ((session.head_counts?.length ?? 0) > 0 || applicableHeadPrices.value.length > 0)
  })

  const paxDraftTotalPax = computed(() =>
    paxDraft.value.reduce((sum, head) => sum + Number(head.qty || 0), 0)
  )

  const paxDraftBaseSubtotal = computed(() => {
    const total = paxDraft.value.reduce((sum, head) => {
      return sum + Number(head.qty || 0) * Number(head.price_snapshot || 0)
    }, 0)
    return Math.round(total * 100) / 100
  })

  const populatePaxDraft = () => {
    const session = cart.value[0]
    const existing = session.head_counts ?? []
    const existingRuleIds = new Set(
      existing.map((head) => Number(head.head_pricing_rule_id ?? head.head_rule?.id)).filter(Boolean)
    )

    const others = applicableHeadPrices.value
      .filter((rule) => !existingRuleIds.has(Number(rule.id)))
      .map((rule) => ({
        id: null,
        head_pricing_rule_id: rule.id,
        label: rule.label,
        price_snapshot: Number(rule.price || 0),
        qty: 0,
      }))

    paxDraft.value = [
      ...existing.map((head) => ({
        id: head.id,
        head_pricing_rule_id: head.head_pricing_rule_id ?? head.head_rule?.id,
        label: head.head_rule?.label ?? 'Pax',
        price_snapshot: Number(head.price_snapshot || 0),
        qty: Number(head.qty || 0),
      })),
      ...others,
    ]
  }

  const clearEditPaxApproval = async () => {
    try {
      await axios.delete(`/${prefix.value}/pos/edit-pax-approval`)
    } catch (error) {
      console.error('Failed to clear pax approval:', error)
    }
  }

  const loadEditPaxUsers = async () => {
    isLoadingEditPaxUsers.value = true
    editPaxLoadError.value = ''

    try {
      const { data } = await axios.get(`/${prefix.value}/pos/edit-pax-users`)
      editPaxUsers.value = data.users ?? []
    } catch (error) {
      editPaxUsers.value = []
      editPaxLoadError.value = error.response?.data?.message || 'Failed to load approver accounts.'
    } finally {
      isLoadingEditPaxUsers.value = false
    }
  }

  const openPaxModal = async () => {
    if (!canEditPax.value) {
      showToastMessage('Pax cannot be edited for this session.')
      return
    }

    paxError.value = ''
    selectedEditPaxApprover.value = null
    editPaxApprovalPassword.value = ''
    editPaxApprovalError.value = ''
    editPaxLoadError.value = ''
    editPaxUsers.value = []
    showEditPaxApprovalModal.value = true

    await clearEditPaxApproval()
    await loadEditPaxUsers()
  }

  const closeEditPaxApprovalModal = async () => {
    showEditPaxApprovalModal.value = false
    selectedEditPaxApprover.value = null
    editPaxApprovalPassword.value = ''
    editPaxApprovalError.value = ''

    await clearEditPaxApproval()
  }

  const selectEditPaxApprover = (user) => {
    selectedEditPaxApprover.value = user
    editPaxApprovalPassword.value = ''
    editPaxApprovalError.value = ''
  }

  const verifyEditPaxApproval = async () => {
    if (!selectedEditPaxApprover.value || !editPaxApprovalPassword.value) {
      editPaxApprovalError.value = 'Select an approver and enter the password.'
      return
    }

    isVerifyingEditPaxPassword.value = true
    editPaxApprovalError.value = ''

    try {
      const { data } = await axios.post(`/${prefix.value}/pos/verify-edit-pax-password`, {
        user_id: selectedEditPaxApprover.value.id,
        password: editPaxApprovalPassword.value,
        table_session_id: cart.value[0].id,
      })

      if (!data.success) {
        editPaxApprovalError.value = data.message || 'Invalid approver account or password.'
        return
      }

      showEditPaxApprovalModal.value = false
      editPaxApprovalPassword.value = ''
      paxError.value = ''

      if (!paxDraft.value.length) {
        populatePaxDraft()
      }

      showPaxModal.value = true
    } catch (error) {
      editPaxApprovalError.value = error.response?.status === 429
        ? 'Too many attempts, please wait and try again.'
        : (error.response?.data?.message || 'Invalid approver account or password.')
    } finally {
      isVerifyingEditPaxPassword.value = false
    }
  }

  const closePaxModal = async () => {
    if (isSavingHeads.value) return

    showEditPaxApprovalModal.value = false
    selectedEditPaxApprover.value = null
    editPaxApprovalPassword.value = ''
    editPaxApprovalError.value = ''

    await clearEditPaxApproval()

    showPaxModal.value = false
    paxDraft.value = []
    paxError.value = ''
  }

  const updatePaxDraftQty = (head) => {
    head.qty = Math.max(0, Math.floor(Number(head.qty || 0)))
  }

  const savePaxModal = async () => {
    if (isSavingHeads.value || !canEditPax.value) return

    if (paxDraftTotalPax.value < 1) {
      paxError.value = 'At least 1 pax is required.'
      return
    }

    const currentHeads = cart.value[0].head_counts ?? []
    const unchanged = currentHeads.every((head) => {
      const draft = paxDraft.value.find((row) => row.id != null && Number(row.id) === Number(head.id))
      return draft && Number(draft.qty) === Number(head.qty)
    }) && paxDraft.value
      .filter((row) => row.id == null)
      .every((row) => Number(row.qty || 0) === 0)

    if (unchanged) {
      closePaxModal()
      return
    }

    isSavingHeads.value = true
    paxError.value = ''

    try {
      const heads = paxDraft.value
        .filter((head) => head.id != null || Number(head.qty || 0) > 0)
        .map((head) => head.id != null
          ? { id: head.id, qty: head.qty }
          : { head_pricing_rule_id: head.head_pricing_rule_id, qty: head.qty })

      const { data } = await axios.put(
        `/${prefix.value}/pos/table-sessions/${cart.value[0].id}/heads`,
        { heads }
      )

      const updated = data.table_session
      cart.value[0].head_counts = updated.head_counts
      cart.value[0].pax = updated.pax
      cart.value[0].total_amount = updated.total_amount

      const index = table_sessions.value.findIndex(
        (session) => Number(session.id) === Number(updated.id)
      )
      if (index !== -1) {
        table_sessions.value[index] = { ...table_sessions.value[index], ...updated }
      }

      showPaxModal.value = false
      paxDraft.value = []
      showToastMessage('Pax updated.')
    } catch (error) {
      if (error.response?.status === 403) {
        await openPaxModal()
        paxError.value = 'Pax edit approval required.'
        return
      }

      paxError.value = error.response?.data?.message || 'Failed to save pax.'
    } finally {
      isSavingHeads.value = false
    }
  }

  const selectTable = (session) => {
    const normalizedSession = normalizeHeadCounts(session)

    cart.value = [normalizedSession]
    selectedAddons.value = mapSessionAddons(normalizedSession.addons ?? [])
    leftovers.value = []
    additionalPax.value = 0
    timeExtensionAmount.value = 0
    resetAddonModalState()
    resetDiscounts()
    resetPayments()
  }

  const removeFromCart = (index) => {
    cart.value.splice(index, 1)
    selectedAddons.value = []
    leftovers.value = []
    additionalPax.value = 0
    timeExtensionAmount.value = 0
    resetAddonModalState()
    resetDiscounts()
    resetPayments()
  }

  const removeAddon = (index) => {
    selectedAddons.value.splice(index, 1)
  }

  const removeLeftover = (index) => {
    leftovers.value.splice(index, 1)
  }

  const resetAddonModalState = () => {
    addonSearch.value = ''
    addonSelectedItems.value = []
  }

  const openAddonModal = () => {
    if (cart.value.length === 0) {
      showToastMessage('Please select a table first.')
      return
    }

    resetAddonModalState()
    showAddonModal.value = true
  }

  const closeAddonModal = () => {
    resetAddonModalState()
    showAddonModal.value = false
  }

  const openLeftoverModal = () => {
    if (cart.value.length === 0) {
      showToastMessage('Please select a table first.')
      return
    }

    leftoverForm.value = getDefaultLeftoverForm()
    showLeftoverModal.value = true
  }

  const closeLeftoverModal = () => {
    leftoverForm.value = getDefaultLeftoverForm()
    showLeftoverModal.value = false
  }

  const openVoidAddonModal = (addon, index) => {
    if (!addon?.id) {
      showToastMessage('Invalid add-on selected.')
      return
    }

    selectedVoidAddon.value = addon
    selectedVoidAddonIndex.value = index
    voidAddonQuantity.value = 1
    voidAddonRemarks.value = ''
    voidAddonError.value = ''
    showVoidAddonModal.value = true
  }

  const closeVoidAddonModal = () => {
    showVoidAddonModal.value = false
    selectedVoidAddon.value = null
    selectedVoidAddonIndex.value = null
    voidAddonQuantity.value = 1
    voidAddonRemarks.value = ''
    voidAddonError.value = ''
  }

  const voidAddon = async () => {
    if (!selectedVoidAddon.value?.id) {
      voidAddonError.value = 'Invalid add-on selected.'
      return
    }

    const remarks = String(voidAddonRemarks.value || '').trim()
    const qtyToVoid = Number(voidAddonQuantity.value || 0)
    const currentQty = Number(selectedVoidAddon.value.quantity || 0)
    const unitPrice = Number(selectedVoidAddon.value.unit_price || 0)
    const addonId = selectedVoidAddon.value.id
    const addonIndex = selectedVoidAddonIndex.value

    if (!remarks) {
      voidAddonError.value = 'Remarks is required.'
      return
    }

    if (qtyToVoid <= 0) {
      voidAddonError.value = 'Void quantity must be at least 1.'
      return
    }

    if (qtyToVoid > currentQty) {
      voidAddonError.value = 'Void quantity cannot be greater than posted quantity.'
      return
    }

    try {
      isLoading.value = true
      voidAddonError.value = ''

      const response = await axios.post(
        `/${prefix.value}/orders/table-session-addons/${addonId}/void`,
        {
          table_session_id: cart.value[0]?.id,
          void_qty: qtyToVoid,
          remarks,
        }
      )

      if (addonIndex !== null && selectedAddons.value[addonIndex]) {
        const remainingQty = currentQty - qtyToVoid

        selectedAddons.value[addonIndex] = {
          ...selectedAddons.value[addonIndex],
          quantity: remainingQty,
          subtotal: remainingQty * unitPrice,
          is_void: remainingQty <= 0 ? 1 : 0,
          void_remarks: remarks,
          void_qty: (Number(selectedAddons.value[addonIndex].void_qty || 0) + qtyToVoid),
        }
      }

      selectedAddons.value = selectedAddons.value.filter(item => Number(item.quantity) > 0)

      if (cart.value.length > 0) {
        cart.value[0] = {
          ...cart.value[0],
          addons: selectedAddons.value,
        }
      }

      const sessionIndex = table_sessions.value.findIndex(
        (session) => Number(session.id) === Number(cart.value[0]?.id)
      )

      if (sessionIndex !== -1) {
        table_sessions.value[sessionIndex] = {
          ...table_sessions.value[sessionIndex],
          addons: selectedAddons.value,
        }
      }

      closeVoidAddonModal()
      showToastMessage(response.data?.message || 'Add-on voided successfully.')
    } catch (error) {
      console.error('Void add-on error:', error)
      voidAddonError.value =
        error.response?.data?.message ||
        error.response?.data?.errors?.void_qty?.[0] ||
        error.response?.data?.errors?.remarks?.[0] ||
        'Failed to void add-on.'
    } finally {
      isLoading.value = false
    }
  }

  const filteredAddonItems = computed(() => {
    const keyword = String(addonSearch.value || '').trim().toLowerCase()

    if (!keyword) return orderable_items.value ?? []

    return (orderable_items.value ?? []).filter((item) => {
      const name = String(item.name ?? '').toLowerCase()
      const category = String(item.category ?? item.category_name ?? '').toLowerCase()
      const type = String(item.type ?? '').toLowerCase()

      return (
        name.includes(keyword) ||
        category.includes(keyword) ||
        type.includes(keyword)
      )
    })
  })

  const isAddonSelected = (itemId) => {
    return addonSelectedItems.value.some((item) => Number(item.item_id) === Number(itemId))
  }

  const toggleAddonSelection = (item) => {
    const existingIndex = addonSelectedItems.value.findIndex(
      (selected) => Number(selected.item_id) === Number(item.id)
    )

    if (existingIndex !== -1) {
      addonSelectedItems.value.splice(existingIndex, 1)
      return
    }

    addonSelectedItems.value.push({
      item_id: item.id,
      name: item.name,
      qty: 1,
      price: Number(item.unit_price ?? item.price ?? 0),
      unit: item.unit ?? null,
    })
  }

  const getAddonSelectedQty = (itemId) => {
    const found = addonSelectedItems.value.find(
      (item) => Number(item.item_id) === Number(itemId)
    )

    return found ? Number(found.qty) : 1
  }

  const updateAddonSelectedQty = (itemId, value) => {
    const found = addonSelectedItems.value.find(
      (item) => Number(item.item_id) === Number(itemId)
    )

    if (!found) return

    const qty = Number(value)
    found.qty = qty > 0 ? qty : 1
  }

  const getAddonSelectedSubtotal = (item) => {
    const found = addonSelectedItems.value.find(
      (selected) => Number(selected.item_id) === Number(item.id)
    )

    if (!found) return 0

    return Number(found.qty || 0) * Number(found.price || 0)
  }

  const addonSelectedTotal = computed(() => {
    return addonSelectedItems.value.reduce((sum, item) => {
      return sum + (Number(item.qty || 0) * Number(item.price || 0))
    }, 0)
  })

  const addSelectedAddonsToCart = async () => {
    if (cart.value.length === 0) {
      showToastMessage('Please select a table first.')
      return
    }

    if (addonSelectedItems.value.length === 0) {
      showToastMessage('Please select at least one add-on item.')
      return
    }

    try {
      isLoading.value = true

      const response = await axios.post(`/${prefix.value}/orders/table-session-addons/store`, {
        table_session_id: cart.value[0].id,
        add_ons: addonSelectedItems.value.map((item) => ({
          item_id: item.item_id,
          name: item.name,
          qty: Number(item.qty),
          price: Number(item.price),
          unit: item.unit ?? null,
        })),
      })

      const updatedAddons = (response.data.addons ?? []).map((addon) => ({
        ...addon,
        quantity: Number(addon.quantity ?? 0),
        unit_price: Number(addon.unit_price ?? 0),
        subtotal: Number(addon.subtotal ?? 0),
        is_void: Number(addon.is_void ?? 0),
        void_remarks: addon.void_remarks ?? '',
      }))

      selectedAddons.value = mapSessionAddons(updatedAddons)

      if (cart.value.length > 0) {
        cart.value[0] = {
          ...cart.value[0],
          addons: updatedAddons,
        }
      }

      const sessionIndex = table_sessions.value.findIndex(
        (session) => Number(session.id) === Number(cart.value[0].id)
      )

      if (sessionIndex !== -1) {
        table_sessions.value[sessionIndex] = {
          ...table_sessions.value[sessionIndex],
          addons: updatedAddons,
        }
      }

      closeAddonModal()
      showToastMessage(response.data.message || 'Add-ons posted successfully.')
    } catch (error) {
      console.error('Post add-ons error:', error)

      if (error.response?.data?.errors) {
        const firstError = Object.values(error.response.data.errors)[0][0]
        showToastMessage(firstError)
      } else {
        showToastMessage(error.response?.data?.message || 'Failed to post add-ons.')
      }
    } finally {
      isLoading.value = false
    }
  }

  const leftoverPreviewTotal = computed(() => {
    return Number(leftoverForm.value.price || 0)
  })

  const addLeftoverToCart = () => {
    if (
      leftoverForm.value.weight === '' ||
      leftoverForm.value.weight === null ||
      leftoverForm.value.weight === undefined ||
      Number(leftoverForm.value.price) < 0 ||
      leftoverForm.value.price === ''
    ) {
      showToastMessage('Please complete the leftover details.')
      return
    }

    leftovers.value.push({
      weight: leftoverForm.value.weight,
      price: Number(leftoverForm.value.price),
      remarks: leftoverForm.value.remarks,
      subtotal: Number(leftoverForm.value.price),
    })

    closeLeftoverModal()
  }

  const requestManagerApproval = (type) => {
    approvalType.value = type
    selectedManager.value = null
    managerPassword.value = ''
    passwordError.value = ''
    showManagerDiscountModal.value = true
  }

  const handleSeniorPWDChange = () => {
    const count = Math.max(0, Math.floor(Number(seniorPax.value || 0)))
    seniorPax.value = Math.min(count, totalPax.value)

    if (seniorPax.value > 0) {
      requestManagerApproval('senior')
    } else {
      resetDiscounts()
    }
  }

  const applyVoucher = async () => {
    try {
      const code = String(voucherCode.value || '').trim()

      if (!code) {
        voucherError.value = 'Please enter a voucher code.'
        voucherSuccess.value = ''
        return
      }

      const response = await axios.get(
        `/${prefix.value}/pos/verify-voucher/${encodeURIComponent(code)}`,
        { timeout: 15000 }
      )

      if (response.data.success) {
        voucherDiscount.value = response.data.voucher.type
        voucherSuccess.value = response.data.message
        voucherError.value = ''
        requestManagerApproval('voucher')
      } else {
        voucherError.value = response.data.message
        voucherSuccess.value = ''
      }
    } catch (error) {
      console.error(error)
      voucherError.value = 'Failed to verify voucher.'
      voucherSuccess.value = ''
    }
  }

  const useManagerAccount = async () => {
    const password = String(managerPassword.value || '').trim()

    if (!selectedManager.value || !password) {
      passwordError.value = 'Select a manager and enter the password.'
      return
    }

    passwordError.value = ''

    try {
      const response = await axios.post(
        `/${prefix.value}/verify-manager-password`,
        {
          manager_id: selectedManager.value.id,
          password,
        },
        { timeout: 15000 }
      )

      if (response.data.success) {
        managerApprovedDiscount.value = true
        appliedDiscountType.value = approvalType.value

        if (approvalType.value === 'senior') {
          isSeniorOrPWD.value = true
          voucherApplied.value = false
        }

        if (approvalType.value === 'voucher') {
          voucherApplied.value = true
          isSeniorOrPWD.value = false
        }

        showManagerDiscountModal.value = false
        managerPassword.value = ''
        passwordError.value = ''
        approvalType.value = null
      } else {
        passwordError.value = response.data.message || 'Invalid manager password.'
      }
    } catch (error) {
      console.error(error)
      passwordError.value = error.response?.data?.message || 'Invalid manager password.'
    }
  }

  const closeManagerModal = () => {
    if (approvalType.value === 'senior' && !managerApprovedDiscount.value) {
      seniorPax.value = 0
      isSeniorOrPWD.value = false
    }

    showManagerDiscountModal.value = false
    selectedManager.value = null
    managerPassword.value = ''
    passwordError.value = ''
  }

  const resetDiscounts = () => {
    managerApprovedDiscount.value = false
    appliedDiscountType.value = null
    voucherApplied.value = false
    voucherDiscount.value = null
    isSeniorOrPWD.value = false
    seniorPax.value = 0
    voucherError.value = ''
    voucherSuccess.value = ''
    selectedManager.value = null
    managerPassword.value = ''
    passwordError.value = ''
  }

  const baseSubtotal = computed(() => {
    if (cart.value.length === 0) return 0

    if (cart.value[0].is_package) {
      return Number(cart.value[0].package_price ?? 0)
    }

    return cart.value[0].head_counts.reduce((sum, head) => {
      return sum + Number(head.subtotal || 0)
    }, 0)
  })

  const addonsTotal = computed(() => {
    return selectedAddons.value.reduce((sum, item) => {
      if (Number(item.is_void) === 1) return sum
      return sum + Number(item.subtotal || 0)
    }, 0)
  })

  // Reserved / admitted pax (the count the base price was computed from).
  const sessionPax = computed(() => {
    if (cart.value.length === 0) return 0

    const session = cart.value[0]

    if (session.is_package) {
      return Number(session.package_pax || session.pax || 0)
    }

    const headQty = (session.head_counts ?? []).reduce(
      (sum, head) => sum + Number(head.qty || 0),
      0
    )

    return headQty || Number(session.pax || 0)
  })

  const totalPax = computed(() => {
    return sessionPax.value
  })

  const perHeadRate = computed(() => {
    if (sessionPax.value <= 0) return 0
    return Number(baseSubtotal.value || 0) / sessionPax.value
  })

  const additionalPaxAmount = computed(() => {
    return Math.max(0, Number(additionalPax.value || 0))
  })

  const timeExtensionCharge = computed(() => {
    return Math.max(0, Number(timeExtensionAmount.value || 0))
  })

  const seniorCount = computed(() => {
    const count = Math.max(0, Math.floor(Number(seniorPax.value || 0)))
    return Math.min(count, totalPax.value)
  })

  const seniorDiscountAmount = computed(() => {
    if (!managerApprovedDiscount.value) return 0
    if (appliedDiscountType.value !== 'senior') return 0

    return Math.round(seniorCount.value * perHeadRate.value * 0.20 * 100) / 100
  })

  const leftoversTotal = computed(() => {
    return leftovers.value.reduce((sum, item) => {
      return sum + Number(item.price || 0)
    }, 0)
  })

  const subtotal = computed(() => {
    return baseSubtotal.value + addonsTotal.value + leftoversTotal.value
      + additionalPaxAmount.value + timeExtensionCharge.value
  })

  const discountAmount = computed(() => {
    if (!managerApprovedDiscount.value) return 0

    const base = Number(baseSubtotal.value || 0)

    if (appliedDiscountType.value === 'senior') {
      return seniorDiscountAmount.value
    }

    if (appliedDiscountType.value === 'voucher' && voucherDiscount.value) {
      const voucherType = String(voucherDiscount.value).trim()

      if (voucherType.includes('%')) {
        const percent = parseFloat(voucherType)
        return isNaN(percent) ? 0 : base * (percent / 100)
      }

      if (
        voucherType === 'Free Meal' ||
        voucherType === 'Free Meal (Bring 2 Companions)'
      ) {
        return base
      }
    }

    return 0
  })

  const totalPrice = computed(() => {
    // return Math.max(0, subtotal.value - discountAmount.value)
    return Math.max(0, subtotal.value - discountAmount.value - reservationFee.value)
  })

  const billBeforeFee = computed(() =>
    Math.max(0, Number(subtotal.value || 0) - Number(discountAmount.value || 0))
  )
  const appliedReservationFee = computed(() =>
    Math.min(Number(reservationFee.value || 0), billBeforeFee.value)
  )
  const refundAmount = computed(() =>
    Math.max(0, Number(reservationFee.value || 0) - billBeforeFee.value)
  )

  const validatePayments = () => {
    if (Number(totalPrice.value || 0) <= 0) return null

    const validLines = paymentLines.value.filter((line) => Number(line.amount || 0) > 0)
    if (!validLines.length) return 'Please add at least one payment method.'

    for (const line of validLines) {
      if (!line.payment_method_id) return 'Please select a payment method.'
      const method = getPaymentMethod(line)
      if (method?.requires_reference && !String(line.reference_no || '').trim()) {
        return `${method.name} reference no. is required.`
      }
    }

    if (Number(totalPaid.value || 0) < Number(totalPrice.value || 0)) {
      return 'Total payment is insufficient.'
    }

    return null
  }

  const checkoutSelectedTable = async () => {
    if (cart.value.length === 0) {
      showToastMessage('Please select a table first.')
      return
    }

    if (isSavingHeads.value) {
      showToastMessage('Please wait for the pax save to finish.')
      return
    }

    const paymentError = validatePayments()

    if (paymentError) {
      showToastMessage(paymentError)
      return
    }

    isLoading.value = true

    try {
      const sessionId = cart.value[0].id

      const response = await axios.post(`/${prefix.value}/orders/store`, {
        table_session_id: cart.value[0].id,
        heads: cart.value[0].head_counts,
        leftovers: leftovers.value,
        base_subtotal: baseSubtotal.value,
        addons_total: addonsTotal.value,
        leftovers_total: leftoversTotal.value,
        subtotal: subtotal.value,
        total_discount: discountAmount.value,
        total_amount: totalPrice.value,
        total_paid: totalPaid.value,
        change_amount: changeAmount.value,
        payments: paymentLines.value
          .filter((line) => Number(line.amount || 0) > 0)
          .map((line) => ({
            payment_method_id: line.payment_method_id,
            amount: Number(line.amount || 0),
            reference_no: lineRequiresReference(line)
              ? String(line.reference_no || '').trim()
              : null,
            remarks: String(line.remarks || '').trim() || null,
          })),
        voucher_code: voucherCode.value,
        voucher_discount: voucherDiscount.value,
        approving_manager: selectedManager.value,
        reservation_fee_used: reservationFee.value,
        refund_amount: refundAmount.value,
        reservation_id: cart.value[0]?.reservation?.id ?? null,  // ← add this
        additional_pax_amount: additionalPaxAmount.value,
        time_extension_amount: timeExtensionCharge.value,
        senior_pax: seniorCount.value,
      })

      voucherCode.value = ''
      voucherSuccess.value = ''
      voucherError.value = ''

      lastOrderNo.value = response.data.order_no
      toastMessage.value = 'Order Successful'
      showToast.value = true
      // showPrintModal.value = true
      printReceipt()

      setTimeout(() => {
        showToast.value = false
      }, 3000)

      cart.value = []
      selectedAddons.value = []
      leftovers.value = []
      additionalPax.value = 0
      timeExtensionAmount.value = 0
      resetAddonModalState()
      resetDiscounts()
      resetPayments()

      table_sessions.value = table_sessions.value.filter((session) => session.id !== sessionId)
    } catch (error) {
      if (error.response) {
        console.error('Validation / Server Error:', error.response.data)

        toastMessage.value = error.response.data.message || 'Checkout failed.'
        showToast.value = true

        setTimeout(() => {
          showToast.value = false
        }, 3000)

        if (error.response.data.errors) {
          const firstError = Object.values(error.response.data.errors)[0][0]
          alert(firstError)
        }
      } else {
        console.error('Unexpected Error:', error)
        alert('Something went wrong.')
      }
    } finally {
      isLoading.value = false
    }
  }

  const filteredTableSessions = computed(() => {
    let result = table_sessions.value

    if (search.value) {
      const keyword = search.value.toLowerCase()
      result = result.filter((session) =>
        (session.table?.name || '').toLowerCase().includes(keyword) ||
        (session.customer_name || '').toLowerCase().includes(keyword) ||
        (session.ref_no || '').toLowerCase().includes(keyword)
      )
    }

    result = result.filter((session) => session.status === 'open')

    return result
  })

  // const printReceipt = () => {
  //   window.open(`/${prefix.value}/orders/${lastOrderNo.value}/pdf`, '_blank')
  //   showPrintModal.value = false
  // }
  const printReceipt = () => {
    const receiptWindow = window.open(`/${prefix.value}/orders/${lastOrderNo.value}/pdf`, '_blank')

    if (receiptWindow) {
      receiptWindow.addEventListener('load', () => {
        receiptWindow.focus()
        receiptWindow.print()
      })
    }
  }

  const showToastMessage = (message) => {
    toastMessage.value = message
    showToast.value = true

    setTimeout(() => {
      showToast.value = false
    }, 3000)
  }

  let interval = null

  onMounted(() => {
    resetPayments()

    interval = setInterval(() => {
      refreshList({ syncCart: false })
    }, 15000)
  })

  onUnmounted(() => {
    clearInterval(interval)
  })

  return {
    search,

    table_sessions,
    managers,
    orderable_items,
    payment_methods,
    activePaymentMethods,
    is_discount_allowed,

    cart,

    showPrintModal,
    isSeniorOrPWD,
    seniorPax,
    additionalPax,
    timeExtensionAmount,
    voucherCode,
    voucherApplied,
    voucherDiscount,

    managerApprovedDiscount,
    appliedDiscountType,
    approvalType,

    showManagerDiscountModal,
    selectedManager,
    managerPassword,
    passwordError,

    isLoading,

    voucherError,
    voucherSuccess,

    toastMessage,
    showToast,

    lastOrderNo,
    loading,

    showSelectTableModal,
    showAddonModal,
    showLeftoverModal,

    showVoidAddonModal,
    selectedVoidAddon,
    voidAddonRemarks,
    voidAddonError,
    voidAddonQuantity,

    addonSearch,
    addonSelectedItems,
    leftovers,
    leftoverForm,
    selectedAddons,

    paymentLines,
    totalPaid,
    totalCashPaid,
    remainingBalance,
    changeAmount,
    addPaymentLine,
    removePaymentLine,
    getPaymentMethod,
    lineRequiresReference,
    lineIsCash,

    filteredAddonItems,

    leftoverPreviewTotal,
    addonSelectedTotal,

    refreshList,
    isSavingHeads,
    showPaxModal,
    paxDraft,
    paxError,
    canEditPax,
    baseHeadRules,
    paxDraftTotalPax,
    paxDraftBaseSubtotal,
    openPaxModal,
    closePaxModal,
    updatePaxDraftQty,
    savePaxModal,
    showEditPaxApprovalModal,
    editPaxUsers,
    selectedEditPaxApprover,
    editPaxApprovalPassword,
    editPaxApprovalError,
    editPaxLoadError,
    isLoadingEditPaxUsers,
    isVerifyingEditPaxPassword,
    closeEditPaxApprovalModal,
    selectEditPaxApprover,
    verifyEditPaxApproval,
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

    requestManagerApproval,
    handleSeniorPWDChange,
    applyVoucher,
    useManagerAccount,
    closeManagerModal,
    resetDiscounts,

    baseSubtotal,
    addonsTotal,
    leftoversTotal,
    subtotal,
    discountAmount,
    totalPrice,
    billBeforeFee,
    appliedReservationFee,
    refundAmount,
    sessionPax,
    totalPax,
    perHeadRate,
    additionalPaxAmount,
    timeExtensionCharge,
    seniorCount,
    seniorDiscountAmount,

    checkoutSelectedTable,

    filteredTableSessions,
    printReceipt,
    getSessionBaseTotal,
    reservationFee
  }
}