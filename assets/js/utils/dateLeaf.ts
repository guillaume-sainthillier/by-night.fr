const monthFormat = new Intl.DateTimeFormat('fr-FR', { month: 'short' })
const weekdayFormat = new Intl.DateTimeFormat('fr-FR', { weekday: 'long' })

/**
 * The three lines of a calendar leaf (the Event:DateBlock component) for a date field's value, with the formats and in
 * the order of the server: leafLines('2026-09-26') → ['Samedi', '26', 'sept']. A missing or malformed date gives a
 * dash.
 *
 * @param value - A date as "YYYY-MM-DD"
 * @returns The weekday, the day and the month
 */
export const leafLines = (value: string): [string, string, string] => {
    const [year, month, day] = value.split('-').map(Number)
    if (!year || !month || !day) {
        return ['', '–', '']
    }

    // Built from its parts: new Date('2026-03-27') is midnight UTC, the day before west of Greenwich
    const date = new Date(year, month - 1, day)
    const weekday = weekdayFormat.format(date)

    return [weekday.charAt(0).toUpperCase() + weekday.slice(1), String(day), monthFormat.format(date).replace('.', '')]
}
