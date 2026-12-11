/**
 * Tests for the calendar leaf lines
 * Run: pnpm test
 */

import { describe, expect, test } from 'vitest'
import { leafLines } from '@/js/utils/dateLeaf'

describe('leafLines', () => {
    test('gives the weekday, the day and the month of the date, in the order of the Twig component', () => {
        expect(leafLines('2026-03-27')).toEqual(['Vendredi', '27', 'mars'])
    })

    test('drops the dot of an abbreviated month, like the trim of the Twig component', () => {
        expect(leafLines('2026-09-26')).toEqual(['Samedi', '26', 'sept'])
    })

    test('gives a dash while the row has no date', () => {
        expect(leafLines('')).toEqual(['', '–', ''])
        expect(leafLines('not-a-date')).toEqual(['', '–', ''])
    })
})
