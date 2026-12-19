import { ref, computed } from 'vue'
import { usePage, router } from '@inertiajs/vue3'
import useRolePrefix from '@/Composables/useRolePrefix'

const todayString = () => {
  const now = new Date()
  const pad = (n) => String(n).padStart(2, '0')
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
}

export function useAuditLogs() {
  const { prefix } = useRolePrefix()
  const page = usePage()

  const logs = computed(() => page.props.logs ?? { data: [], links: [] })
  const modules = computed(() => page.props.modules ?? [])

  const startDate = ref(page.props.filters?.start_date ?? todayString())
  const endDate = ref(page.props.filters?.end_date ?? startDate.value)
  const event = ref(page.props.filters?.event ?? '')
  const module = ref(page.props.filters?.module ?? '')
  const search = ref(page.props.filters?.search ?? '')
  const loading = ref(false)
  const viewingLog = ref(null)

  const visitOptions = {
    preserveState: true,
    preserveScroll: true,
    only: ['logs', 'modules', 'filters'],
    onStart: () => { loading.value = true },
    onFinish: () => { loading.value = false },
  }

  const query = () => ({
    start_date: startDate.value || undefined,
    end_date: endDate.value || undefined,
    event: event.value || undefined,
    module: module.value || undefined,
    search: search.value.trim() || undefined,
  })

  const applyFilters = () => {
    router.get(route(`${prefix.value}.audit-logs`), query(), visitOptions)
  }

  const showToday = () => {
    startDate.value = todayString()
    endDate.value = startDate.value
    applyFilters()
  }

  const resetFilters = () => {
    event.value = ''
    module.value = ''
    search.value = ''
    showToday()
  }

  const goToPage = (url) => {
    if (!url || loading.value) return
    router.get(url, {}, visitOptions)
  }

  const pageLinks = computed(() =>
    (logs.value.links ?? []).map((link) => ({
      ...link,
      label: String(link.label)
        .replace('&laquo;', '«')
        .replace('&raquo;', '»')
        .replace(/&[a-z]+;/g, '')
        .trim(),
    }))
  )

  const rangeLabel = computed(() => {
    const { from, to, total } = logs.value
    if (!total) return 'No records'
    return `Showing ${from}–${to} of ${total}`
  })

  const FIELDS_IN_SUMMARY = 2

  // One short line for the table; the full values are in the View modal.
  const changeSummary = (log) => {
    const changes = log.changes ?? []
    const count = changes.length

    if (log.event === 'created') return `New record · ${count} field${count === 1 ? '' : 's'}`
    if (log.event === 'deleted') return `Record removed · ${count} field${count === 1 ? '' : 's'}`
    if (count === 0) return 'No field details'

    const names = changes.slice(0, FIELDS_IN_SUMMARY).map((change) => fieldLabel(change.field))
    const more = count - names.length

    return `Changed ${names.join(', ')}${more > 0 ? ` +${more} more` : ''}`
  }

  const openLog = (log) => { viewingLog.value = log }
  const closeLog = () => { viewingLog.value = null }

  const fieldLabel = (field) =>
    String(field)
      .replace(/_/g, ' ')
      .replace(/\bid\b/gi, 'ID')
      .replace(/^\w/, (c) => c.toUpperCase())

  const displayValue = (value) => {
    if (value === null || value === undefined || value === '') return '—'
    if (value === true) return 'Yes'
    if (value === false) return 'No'
    return String(value)
  }

  const formatDateTime = (value) => {
    if (!value) return '—'
    const date = new Date(String(value).replace(' ', 'T'))
    if (Number.isNaN(date.getTime())) return value
    return date.toLocaleString('en-US', {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
      second: '2-digit',
    })
  }

  const eventClass = (value) => ({
    created: 'bg-green-100 text-green-800',
    updated: 'bg-blue-100 text-blue-800',
    deleted: 'bg-red-100 text-red-800',
  }[value] ?? 'bg-gray-100 text-gray-700')

  return {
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
  }
}
