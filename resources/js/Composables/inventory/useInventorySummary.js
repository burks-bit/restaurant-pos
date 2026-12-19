import { ref, reactive, computed, watch } from 'vue'
import { usePage, router } from '@inertiajs/vue3'
import useRolePrefix from '@/Composables/useRolePrefix'

export function useInventorySummary() {
  const { prefix } = useRolePrefix()
  const page = usePage()

  const items = ref(page.props.items ?? [])
  const weeklyItems = ref(page.props.weeklyItems ?? [])
  const inventoryMovements = ref(page.props.inventoryMovements ?? [])
  const categories = ref(page.props.categories ?? [])

  const selectedCategory = ref('')
  const selectedType = ref('')
  const search = ref(page.props.filters?.search ?? '')
  const selectedDate = ref(page.props.filters?.date ?? '')
  const selectedWeek = ref(page.props.filters?.week ?? '')
  const activeView = ref(page.props.filters?.view === 'weekly' ? 'weekly' : 'daily')
  const loadedDate = ref(selectedDate.value)

  const drafts = reactive({})
  const savingIds = reactive({})

  const initDrafts = (list, date) => {
    Object.keys(drafts).forEach((key) => delete drafts[key])
    ;(list || []).forEach((item) => {
      drafts[item.id] = {
        actual_final_count: item.actual_final_count ?? '',
        remarks: item.daily_remarks ?? '',
      }
    })
    loadedDate.value = date
  }

  initDrafts(items.value, loadedDate.value)

  const addMissingDrafts = (list) => {
    ;(list || []).forEach((item) => {
      if (!(item.id in drafts)) {
        drafts[item.id] = {
          actual_final_count: item.actual_final_count ?? '',
          remarks: item.daily_remarks ?? '',
        }
      }
    })
  }

  watch(
    () => page.props.items,
    (newItems) => {
      items.value = newItems ?? []
      const propDate = page.props.filters?.date ?? selectedDate.value

      if (propDate !== loadedDate.value) {
        selectedDate.value = propDate
        initDrafts(items.value, propDate)
      } else {
        addMissingDrafts(items.value)
      }
    }
  )

  watch(
    () => page.props.categories,
    (newCategories) => {
      categories.value = newCategories ?? []
    }
  )

  watch(
    () => page.props.weeklyItems,
    (newItems) => {
      weeklyItems.value = newItems ?? []
    }
  )

  watch(
    () => page.props.filters?.week,
    (newWeek) => {
      if (newWeek) selectedWeek.value = newWeek
    }
  )

  const getItemType = (item) => {
    if (item.is_dry === null || item.is_dry === undefined || item.is_dry === '') {
      return 0
    }
    return Number(item.is_dry)
  }

  const itemTypeLabels = {
    0: 'Wet',
    1: 'Dry',
    2: 'Vegetable',
  }

  const matchesFilters = (item) => {
    const matchesSearch =
      !search.value ||
      (item.name || '').toLowerCase().includes(search.value.toLowerCase())

    const matchesCategory =
      !selectedCategory.value || item.category_id == selectedCategory.value

    const matchesType =
      selectedType.value === '' ||
      getItemType(item) === Number(selectedType.value)

    return matchesSearch && matchesCategory && matchesType
  }

  const withTypeLabel = (item) => {
    const itemType = getItemType(item)
    return {
      ...item,
      item_type_label: item.item_type ?? itemTypeLabels[itemType] ?? 'Wet',
    }
  }

  const filteredItems = computed(() => {
    return items.value
      .filter(matchesFilters)
      .map(withTypeLabel)
  })

  const filteredWeeklyItems = computed(() => {
    return weeklyItems.value
      .filter(matchesFilters)
      .map(withTypeLabel)
  })

  const totalItems = computed(() => items.value.length)

  const totalStockQuantity = computed(() => {
    return items.value.reduce(
      (sum, item) => sum + Number(item.current_quantity || 0),
      0
    )
  })

  const lowStockItems = computed(() => {
    return items.value.filter((item) => Number(item.current_quantity || 0) <= 5).length
  })

  const reloadForDate = () => {
    if (!selectedDate.value) return

    router.get(
      route(`${prefix.value}.inventory`),
      { date: selectedDate.value },
      {
        preserveState: true,
        preserveScroll: true,
        only: ['items', 'filters', 'inventoryMovements'],
      }
    )
  }

  const saveDailyRecord = (item) => {
    if (savingIds[item.id]) return

    savingIds[item.id] = true
    const draft = drafts[item.id] ?? { actual_final_count: '', remarks: '' }
    const actualFinalCount = draft.actual_final_count

    router.post(
      route(`${prefix.value}.inventory.daily-record`, item.id),
      {
        record_date: selectedDate.value,
        actual_final_count:
          actualFinalCount === '' || actualFinalCount === null
            ? null
            : actualFinalCount,
        remarks: draft.remarks || '',
      },
      {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => {
          savingIds[item.id] = false
        },
      }
    )
  }

  const reloadForWeek = () => {
    if (!selectedWeek.value) return

    router.get(
      route(`${prefix.value}.inventory`),
      { date: selectedDate.value, week: selectedWeek.value, view: 'weekly' },
      {
        preserveState: true,
        preserveScroll: true,
        only: ['weeklyItems', 'filters'],
      }
    )
  }

  const shiftWeek = (days) => {
    if (!selectedWeek.value) return

    const date = new Date(`${selectedWeek.value}T00:00:00`)
    date.setDate(date.getDate() + days)

    const year = date.getFullYear()
    const month = String(date.getMonth() + 1).padStart(2, '0')
    const day = String(date.getDate()).padStart(2, '0')

    selectedWeek.value = `${year}-${month}-${day}`
    reloadForWeek()
  }

  const weekRangeLabel = computed(() => {
    if (!selectedWeek.value) return ''

    const start = new Date(`${selectedWeek.value}T00:00:00`)
    const end = new Date(start)
    end.setDate(end.getDate() + 6)

    const format = (date) =>
      date.toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
      })

    return `${format(start)} - ${format(end)}`
  })

  const generatePdfReport = () => {
    const params =
      activeView.value === 'weekly'
        ? {
            view: 'weekly',
            week: selectedWeek.value,
            category_id: selectedCategory.value || '',
            item_type: selectedType.value !== '' ? selectedType.value : 'all',
            search: search.value || '',
          }
        : {
            date: selectedDate.value,
            category_id: selectedCategory.value || '',
            item_type: selectedType.value !== '' ? selectedType.value : 'all',
            search: search.value || '',
          }

    const url = route(`${prefix.value}.inventory.general-report`, params)

    window.open(url, '_blank')
  }

  return {
    items,
    weeklyItems,
    inventoryMovements,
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
  }
}
