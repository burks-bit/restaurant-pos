import { ref, computed } from 'vue'
import axios from 'axios'
import { usePage } from '@inertiajs/vue3'
import useRolePrefix from '@/Composables/useRolePrefix'

export function usePayrollGenerate() {
  const { prefix } = useRolePrefix()
  const page = usePage()
  
  const branches = computed(() => page.props.branches ?? [])
  console.log('Branches in usePayrollGenerate:', branches.value)

  const filters = ref({
    start_date: '',
    end_date: '',
    branch_id: '',
  })

  const employees = ref([])
  const selectedEmployeeIds = ref([])
  const isLoading = ref(false)

  const toggleEmployee = (id) => {
  if (selectedEmployeeIds.value.includes(id)) {
    selectedEmployeeIds.value = selectedEmployeeIds.value.filter(i => i !== id)
  } else {
    selectedEmployeeIds.value.push(id)
  }
}

const toggleAll = (checked) => {
  selectedEmployeeIds.value = checked ? employees.value.map(e => e.id) : []
}

const allSelected = computed(() =>
  employees.value.length > 0 &&
  selectedEmployeeIds.value.length === employees.value.length
)

const selectedEmployees = computed(() =>
  employees.value.filter((e) => selectedEmployeeIds.value.includes(e.id))
)

const hasMissingDailyRate = (employee) =>
  !employee.has_daily_rate || Number(employee.daily_rate || 0) <= 0

const hasUncomputedPay = (employee) => {
  const days = Number(employee.total_days || 0)
  const hours = Number(employee.total_hours || 0)
  const gross = Number(employee.total_earnings)

  return (days === 0 && hours === 0) || !Number.isFinite(gross) || gross <= 0
}

const selectedInvalidEmployees = computed(() =>
  selectedEmployees.value.filter(
    (employee) => hasMissingDailyRate(employee) || hasUncomputedPay(employee)
  )
)

const hasSelectedInvalidEmployees = computed(
  () => selectedInvalidEmployees.value.length > 0
)

const canPostPayroll = computed(
  () => selectedEmployeeIds.value.length > 0 && !hasSelectedInvalidEmployees.value
)

const showValidationModal = ref(false)
const validationMessage = ref('')
const validationEmployees = ref([])

const openValidationModal = (message, employeesToShow = []) => {
  validationMessage.value = message
  validationEmployees.value = employeesToShow
  showValidationModal.value = true
}

const closeValidationModal = () => {
  showValidationModal.value = false
  validationMessage.value = ''
  validationEmployees.value = []
}

const openSelectedValidation = () => {
  const missingRate = selectedInvalidEmployees.value.filter(hasMissingDailyRate)

  if (missingRate.length > 0) {
    openValidationModal(
      'The following employees have no daily rate in employment details, define first and regenerate this payroll.',
      missingRate
    )
    return
  }

  if (selectedInvalidEmployees.value.length > 0) {
    openValidationModal(
      'The following employees have 0 days and 0 hours or no computed gross pay, uncheck them or regenerate this payroll.',
      selectedInvalidEmployees.value
    )
  }
}

// Update grandTotal to only sum selected
// const grandTotal = computed(() => {
//   return employees.value
//     .reduce((sum, e) => sum + Number(e.total_earnings || 0), 0)
//     .toFixed(2)
// })
const grandTotal = computed(() => {
  return employees.value
    .reduce((sum, e) => sum + Number(e.total_earnings || 0), 0)
    .toFixed(2)
})

// Automatically compute the monetary value of an employee's lates for the
// given cutoff: (total_late minutes / 60 hours) * hourly rate.
const lateAmount = (emp) => {
  const minutes = Number(emp.total_late || 0)
  const hourlyRate = Number(emp.hourly_rate || 0)
  return Math.round((minutes / 60) * hourlyRate * 100) / 100
}

  const resetState = () => {
    filters.value = {
      start_date: '',
      end_date: '',
      branch_id: '',
    }
    employees.value = []
    selectedEmployeeIds.value = []
    closeValidationModal()
  }

  const getSchedules = async () => {
    if (!filters.value.start_date || !filters.value.end_date) {
      alert('Please select cutoff dates.')
      return
    }

    try {
      isLoading.value = true

      console.log('Fetching payroll summary with filters:', filters.value)

      const { data } = await axios.get(`/${prefix.value}/payroll/summary`, {
        params: filters.value,
      })

      employees.value = data ?? []
      console.log('Fetched employees:', employees.value)
      selectedEmployeeIds.value = []

      const missingRates = employees.value.filter(hasMissingDailyRate)
      if (missingRates.length > 0) {
        openValidationModal(
          'The following employees have no daily rate in employment details, define first and regenerate this payroll.',
          missingRates
        )
      }
    } catch (error) {
      console.error(error)
      alert('Failed to fetch payroll preview.')
    } finally {
      isLoading.value = false
    }
  }

// Update postPayroll to only post selected
const postPayroll = async () => {
  if (selectedEmployeeIds.value.length === 0) {
    alert('Please select at least one employee.')
    return
  }

  if (!canPostPayroll.value) {
    openSelectedValidation()
    return
  }

  if (!confirm('Are you sure you want to post this payroll?')) return

  try {
    isLoading.value = true

    const payloadEmployees = selectedEmployees.value.map(e => ({
      ...e,
      late_amount: lateAmount(e),
    }))

    await axios.post(route(`${prefix.value}.payroll.post`), {
      ...filters.value,
      employees: payloadEmployees,
    })

    alert('Payroll posted successfully.')
    resetState()
  } catch (error) {
    console.error(error.response?.data || error)

    const data = error.response?.data
    if (error.response?.status === 422 && data?.message) {
      openValidationModal(data.message, data.employees ?? [])
      return
    }

    alert('Failed to post payroll.')
  } finally {
    isLoading.value = false
  }
}

  return {
    filters,
    employees,
    isLoading,
    grandTotal,
    lateAmount,
    getSchedules,
    postPayroll,

    branches,
    selectedEmployeeIds,
    allSelected,
    toggleEmployee,
    toggleAll,

    selectedInvalidEmployees,
    hasSelectedInvalidEmployees,
    canPostPayroll,

    showValidationModal,
    validationMessage,
    validationEmployees,
    openSelectedValidation,
    closeValidationModal,
  }
}