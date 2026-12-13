import { ref, computed, watch } from 'vue'
import axios from 'axios'
import { usePage } from '@inertiajs/vue3'
import useRolePrefix from '@/Composables/useRolePrefix'

export function usePayrollDetails(payroll) {

  const { props } = usePage()

  const earning_types = ref(props.earning_types ?? [])
  const deduction_types = ref(props.deduction_types ?? [])

  const { prefix } = useRolePrefix()

  const payrollItems = ref([])
  const isLoading = ref(false)

  watch(
    () => payroll?.items,
    (items) => {
      payrollItems.value = (items || []).map((item) => ({ ...item }))
    },
    { immediate: true, deep: true }
  )

  // ─── Search ────────────────────────────────────────────────────────────────

  const searchQuery = ref('')

  const filteredPayrollItems = computed(() => {
    const query = searchQuery.value.trim().toLowerCase()
    if (!query) return payrollItems.value

    return payrollItems.value.filter((item) => {
      const fullName = `${item.employee?.first_name || ''} ${item.employee?.last_name || ''}`.toLowerCase()
      const code = (item.employee?.employee_code || '').toLowerCase()
      return fullName.includes(query) || code.includes(query)
    })
  })

  const selectedIds = ref([])

  const isAllSelected = computed(() => {
    const total = filteredPayrollItems.value.length
    return total > 0 && selectedIds.value.every((id) =>
      filteredPayrollItems.value.some((item) => item.id === id)
    ) && filteredPayrollItems.value.every((item) => selectedIds.value.includes(item.id))
  })

  const toggleSelectAll = (event) => {
    if (event.target.checked) {
      const ids = filteredPayrollItems.value.map((item) => item.id)
      selectedIds.value = [...new Set([...selectedIds.value, ...ids])]
    } else {
      const idsToRemove = new Set(filteredPayrollItems.value.map((item) => item.id))
      selectedIds.value = selectedIds.value.filter((id) => !idsToRemove.has(id))
    }
  }

  // ─── Net Pay ───────────────────────────────────────────────────────────────
  // Net pay is always derived client-side as gross pay + earnings − deductions,
  // rather than trusting a possibly-stale emp.net_pay value from the server.
  // When the earnings/deductions lists are available they are summed directly
  // (so the column reacts immediately after posting); otherwise we fall back
  // to the stored totals.

  const getNetPay = (employee) => {
    const gross = Number(employee.gross_pay || 0)
    const earnings = (employee.earnings?.length
      ? sumEarnings(employee.earnings)
      : Number(employee.total_earnings || 0))
    const deductions = (employee.deductions?.length
      ? sumDeductions(employee.deductions)
      : Number(employee.total_deductions || 0))
    return gross + earnings - deductions
  }

  // ─── Deductions ────────────────────────────────────────────────────────────

  const showDeductionModal = ref(false)
  const missingDeductionTemplateTypes = ref([])

  // Statutory types expected for each cutoff. The missing-template notice is
  // shown only on these fields for the payroll's cutoff.
  const TEMPLATE_NOTICE_TYPES_BY_CUTOFF = {
    '15th': ['sss', 'pag-ibig'],
    '30th': ['sss', 'philhealth'],
  }

  const makeDeductionForm = () => ({
    payroll_item_id: null,
    employee_id: null,
    employee_name: '',
    amounts: Object.fromEntries(deduction_types.value.map((t) => [t.name, 0])),
  })

  const deductionForm = ref(makeDeductionForm())

  const buildDeductionsFromForm = () => {
    return deduction_types.value
      .map((t) => ({
        id: `${deductionForm.value.payroll_item_id}-${t.name}`,
        deduction_type: t.name,
        amount: Number(deductionForm.value.amounts[t.name] || 0),
        remarks: null,
      }))
      .filter((d) => d.amount > 0)
  }

  const sumDeductions = (list) => {
    return list.reduce((sum, d) => sum + Number(d.amount || 0), 0)
  }

  // 15th cutoff covers the 26th–10th period, 30th covers 11th–25th.
  // Derive which set of template details applies from the payroll end date.
  const payrollCutoff = computed(() => {
    const end = payroll?.cutoff_end
    if (!end) return null

    const day = Number(String(end).slice(8, 10))
    if (!day) return null

    return day <= 10 ? '15th' : '30th'
  })

  const getMatchingDeductionDetails = (employee) => {
    const cutoff = payrollCutoff.value

    return (employee.employee?.deduction_template?.details || [])
      .filter((detail) => !cutoff || (detail.cutoff ?? '15th') === cutoff)
  }

  const getDeductionDefaults = (employee) => {
    return getMatchingDeductionDetails(employee).reduce((acc, detail) => {
      const name = detail.deduction_type?.name
      if (name) acc[name] = Number(detail.default_value || 0)
      return acc
    }, {})
  }

  const openDeductionModal = (employee) => {
    const saved = employee.deductions || []
    const defaults = getDeductionDefaults(employee)
    const savedAmounts = new Map(
      saved.map((d) => [d.deduction_type, Number(d.amount || 0)])
    )

    // Track which statutory types have no template row for this payroll's
    // cutoff so each input can explain why it is empty.
    const definedTypes = new Set(
      getMatchingDeductionDetails(employee)
        .map((detail) => String(detail.deduction_type?.name ?? '').toLowerCase())
        .filter(Boolean)
    )

    const expectedTypes = TEMPLATE_NOTICE_TYPES_BY_CUTOFF[payrollCutoff.value] ?? []

    missingDeductionTemplateTypes.value = expectedTypes
      .filter((name) => !definedTypes.has(name))
      .map((name) =>
        deduction_types.value.find(
          (t) => String(t.name).toLowerCase() === name
        )?.name
      )
      .filter(Boolean)

    // Template defaults are the base values; any deduction already posted for
    // this payroll item overrides only its own type. Previously the presence of
    // any saved row (e.g. auto-posted Tardiness) discarded the template values
    // entirely, leaving SSS/Pag-ibig blank for late employees.
    const amounts = Object.fromEntries(
      deduction_types.value.map((t) => [
        t.name,
        savedAmounts.has(t.name) ? savedAmounts.get(t.name) : (defaults[t.name] ?? 0),
      ])
    )
    deductionForm.value = {
      payroll_item_id: employee.id,
      employee_id: employee.employee_id,
      employee_name: `${employee.employee?.first_name || ''} ${employee.employee?.last_name || ''}`.trim(),
      amounts,
    }
    showDeductionModal.value = true
  }

  const closeDeductionModal = () => {
    showDeductionModal.value = false
    missingDeductionTemplateTypes.value = []
  }

  const submitDeduction = async () => {
    const payrollItemId = deductionForm.value.payroll_item_id

    try {
      isLoading.value = true

      const response = await axios.post(
        route(`${prefix.value}.payroll.deduction.post`, payroll.id),
        deductionForm.value
      )

      const updatedItem =
        response?.data?.payroll_item ||
        response?.data?.item ||
        response?.data?.data ||
        null

      const index = payrollItems.value.findIndex((item) => item.id === payrollItemId)

      if (index !== -1) {
        if (updatedItem) {
          payrollItems.value[index] = {
            ...payrollItems.value[index],
            ...updatedItem,
          }
        } else {
          const newList = buildDeductionsFromForm()
          payrollItems.value[index] = {
            ...payrollItems.value[index],
            deductions: newList,
            total_deductions: sumDeductions(newList),
          }
        }

        if (
          showViewDeductionsModal.value &&
          viewDeductions.value.payroll_item_id === payrollItemId
        ) {
          viewDeductions.value.list = payrollItems.value[index].deductions || []
        }
      }

      selectedIds.value = []
      closeDeductionModal()
    } catch (error) {
      console.error(error)
      alert('Failed to save deduction.')
    } finally {
      isLoading.value = false
    }
  }

  // ─── View Deductions ───────────────────────────────────────────────────────

  const showViewDeductionsModal = ref(false)
  const viewDeductions = ref({
    employee_name: '',
    payroll_item_id: null,
    list: [],
    earnings: [],
    cutoff: null,
    templateDeductions: [],
  })

  const viewDeductionsTotal = computed(() => {
    return viewDeductions.value.list
      .reduce((sum, d) => sum + Number(d.amount || 0), 0)
      .toFixed(2)
  })

  const viewTemplateDeductionsTotal = computed(() => {
    return viewDeductions.value.templateDeductions
      .reduce((sum, d) => sum + Number(d.amount || 0), 0)
      .toFixed(2)
  })

  const isTemplateDeductionPosted = (typeName) => {
    return viewDeductions.value.list.some(
      (d) => d.deduction_type === typeName
    )
  }

  const hasPendingTemplateDeductions = computed(() => {
    return viewDeductions.value.templateDeductions.some(
      (d) => !isTemplateDeductionPosted(d.type)
    )
  })

  const viewEarningsTotal = computed(() => {
    return viewDeductions.value.earnings
      .reduce((sum, e) => sum + Number(e.amount || 0), 0)
      .toFixed(2)
  })

  const openViewDeductions = (employee) => {
    const defaults = getDeductionDefaults(employee)

    viewDeductions.value = {
      employee_name: `${employee.employee?.first_name || ''} ${employee.employee?.last_name || ''}`.trim(),
      payroll_item_id: employee.id,
      list: employee.deductions || [],
      earnings: employee.earnings || [],
      cutoff: payrollCutoff.value,
      templateDeductions: Object.entries(defaults)
        .map(([type, amount]) => ({ type, amount: Number(amount || 0) }))
        .filter((d) => d.amount > 0),
    }
    showViewDeductionsModal.value = true
  }

  const closeViewDeductions = () => {
    showViewDeductionsModal.value = false
  }

  // ─── Earnings ──────────────────────────────────────────────────────────────

  const showEarningsModal = ref(false)

  const makeEarningsForm = () => ({
    payroll_item_id: null,
    employee_id: null,
    employee_name: '',
    amounts: Object.fromEntries(earning_types.value.map((t) => [t.name, 0])),
  })

  const earningsForm = ref(makeEarningsForm())

  const getEarningAmount = (employee, typeName) => {
    const row = (employee.earnings || []).find(
      (e) => e.earning_type === typeName
    )
    if (row) return Number(row.amount || 0)

    if (typeName === 'Overtime') {
      return Number(employee.overtime_amount || 0)
    }

    return 0
  }

  const buildEarningsFromForm = () => {
    return earning_types.value
      .map((t) => ({
        id: `${earningsForm.value.payroll_item_id}-${t.name}`,
        earning_type: t.name,
        amount: Number(earningsForm.value.amounts[t.name] || 0),
        remarks: null,
      }))
      .filter((e) => e.amount > 0)
  }

  const sumEarnings = (list) => {
    return list.reduce((sum, e) => sum + Number(e.amount || 0), 0)
  }

  const openEarningsModal = (employee) => {
    const amounts = Object.fromEntries(
      earning_types.value.map((t) => [t.name, getEarningAmount(employee, t.name)])
    )
    earningsForm.value = {
      payroll_item_id: employee.id,
      employee_id: employee.employee_id,
      employee_name: `${employee.employee?.first_name || ''} ${employee.employee?.last_name || ''}`.trim(),
      amounts,
    }
    showEarningsModal.value = true
  }

  const closeEarningsModal = () => {
    showEarningsModal.value = false
  }

  const submitEarnings = async () => {
    const payrollItemId = earningsForm.value.payroll_item_id

    try {
      isLoading.value = true

      const response = await axios.post(
        route(`${prefix.value}.payroll.earnings.post`, payroll.id),
        earningsForm.value
      )

      const updatedItem =
        response?.data?.payroll_item ||
        response?.data?.item ||
        response?.data?.data ||
        null

      const index = payrollItems.value.findIndex((item) => item.id === payrollItemId)

      if (index !== -1) {
        if (updatedItem) {
          // The backend returns the item with its earnings relation loaded but
          // does not persist a total_earnings column, so derive it locally to
          // keep the Net Pay column reactive.
          const newEarnings = updatedItem.earnings || []
          payrollItems.value[index] = {
            ...payrollItems.value[index],
            ...updatedItem,
            earnings: newEarnings,
            total_earnings: sumEarnings(newEarnings),
          }
        } else {
          const newList = buildEarningsFromForm()
          payrollItems.value[index] = {
            ...payrollItems.value[index],
            earnings: newList,
            total_earnings: sumEarnings(newList),
          }
        }
      }

      closeEarningsModal()
    } catch (error) {
      console.error(error)
      alert('Failed to save earnings.')
    } finally {
      isLoading.value = false
    }
  }

  // ─── Totals ────────────────────────────────────────────────────────────────
  // Totals are computed off filteredPayrollItems so they reflect what's on screen
  // when a search is active.

  const grandTotalEarnings = computed(() => {
    return filteredPayrollItems.value
      .reduce((sum, employee) => sum + Number(employee.gross_pay || 0), 0)
      .toFixed(2)
  })

  const grandTotalDeductions = computed(() => {
    return filteredPayrollItems.value
      .reduce((sum, employee) => sum + Number(employee.total_deductions || 0), 0)
      .toFixed(2)
  })

  const grandTotalNetPay = computed(() => {
    return filteredPayrollItems.value
      .reduce((sum, employee) => sum + getNetPay(employee), 0)
      .toFixed(2)
  })

  // ─── Utilities ─────────────────────────────────────────────────────────────

  const formatDate = (date) => new Date(date).toLocaleDateString()

  const printSinglePayslip = (employee) => {
    const url = route(`${prefix.value}.payroll.payslip.print.single`, {
      payroll: payroll.id,
      payrollItem: employee.id,
    })
    window.open(url, '_blank')
  }

  const printSelectedPayslips = () => {
    const url = route(`${prefix.value}.payroll.payslip.print.selected`, payroll.id)
    const queryString = selectedIds.value
      .map((id) => `ids[]=${encodeURIComponent(id)}`)
      .join('&')
    window.open(`${url}?${queryString}`, '_blank')
  }

  // ─── Excel Export ──────────────────────────────────────────────────────────

  const downloadExcel = () => {
    const url = route(`${prefix.value}.payroll.export.excel`, payroll.id)
    window.open(url, '_blank')
  }

  // ─── Excel Import ──────────────────────────────────────────────────────────

  const excelFileInput = ref(null)
  const isUploadingExcel = ref(false)

  const uploadExcel = async (event) => {
    const file = event.target.files?.[0]
    if (!file) return

    const formData = new FormData()
    formData.append('file', file)

    isUploadingExcel.value = true
    try {
      const { data } = await axios.post(
        route(`${prefix.value}.payroll.excel.import`, payroll.id),
        formData,
        { headers: { 'Content-Type': 'multipart/form-data' } }
      )

      alert(data?.message || 'Payroll Excel imported successfully.')
      // Reload so the imported earnings, deductions and recomputed net pay
      // are reflected on the page.
      window.location.reload()
    } catch (error) {
      console.error(error)
      // Show the backend's validation message when available, otherwise a
      // generic message.
      const message =
        error.response?.data?.message ||
        error.response?.data?.errors?.file?.[0] ||
        'Failed to import the payroll Excel file.'
      alert(message)
    } finally {
      isUploadingExcel.value = false
      if (event.target) event.target.value = ''
    }
  }

  const formatCurrency = (value) => {
    return Number(value || 0).toLocaleString('en-US', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })
  }

  return {
    earning_types,
    deduction_types,

    payrollItems,
    filteredPayrollItems,
    searchQuery,
    isLoading,

    selectedIds,
    isAllSelected,
    toggleSelectAll,

    getNetPay,

    showDeductionModal,
    missingDeductionTemplateTypes,
    deductionForm,
    openDeductionModal,
    closeDeductionModal,
    submitDeduction,

    showViewDeductionsModal,
    viewDeductions,
    viewDeductionsTotal,
    viewTemplateDeductionsTotal,
    isTemplateDeductionPosted,
    hasPendingTemplateDeductions,
    openViewDeductions,
    closeViewDeductions,
    viewEarningsTotal,

    showEarningsModal,
    earningsForm,
    openEarningsModal,
    closeEarningsModal,
    submitEarnings,

    grandTotalEarnings,
    grandTotalDeductions,
    grandTotalNetPay,

    formatDate,
    formatCurrency,
    printSinglePayslip,
    printSelectedPayslips,

    downloadExcel,

    excelFileInput,
    isUploadingExcel,
    uploadExcel,
  }
}