# Accessibility: findings of the initial review (issue #346)

[Version française](ACCESSIBILITE.md)

Review of December 2026, with axe-core 4.10.3 in Chromium (GLPI 11, default theme and the dark “midnight”
palette), then with the keyboard, at 640 and 320 px wide. This is not a full conformance audit: no real
screen reader or touch device was tried, and not every form was walked through with the keyboard.

## Plugin (WCAG 2.2 criteria)

| Screen | Criterion | Finding | Status |
|---|---|---|---|
| Signature page (GLPI account) | 3.1.1 | The page always declared French | Fixed |
| Signature pages | 1.3.1, 4.1.2 | Unnamed comment field, unlabelled marker fields, no main landmark | Fixed |
| Signature pages | 4.1.3, 3.3.1 | Messages, errors and final screen neither announced nor tied to fields | Fixed |
| Signature pages | 1.1.1 | Document drawn as an image: a link opens the PDF file | Mitigated (PDF not tagged) |
| Signature pages | 2.1.1 | Signing without a mouse: “Type my name”, now mentioned under the instruction | Fixed when the entity allows typed names |
| Signature pages | 3.3.2 | Greyed-out confirmation button with no explanation | Fixed |
| Signature pages | 1.4.11, 2.5.8 | Faint field borders, checkbox and lists too small | Fixed |
| Visual condition report | 2.1.1, 2.4.3 | Markers could only be added, moved and described with a mouse | Fixed |
| Visual condition report and PDF | 1.4.1 | Severity shown by colour only | Fixed (round or square) |
| Assignment and maintenance records, dark palette | 1.4.3 | Unreadable view captions | Fixed |
| Lists and tabs | 1.3.1 | Action columns without header, movement signature shown by an icon only | Fixed |
| Settings, fleet steering | 4.1.2 | Unnamed health score colours and thresholds | Fixed |
| Record, stock, deadlines at 320 px | 1.4.10 | Horizontal overflow | Mostly fixed |
| Equipment compliance | 1.3.1 | Column without header | To fix |
| My signatures at 320 px | 1.4.10 | The “Sign” button requires scrolling the table | To improve |
| Preview and PDF | 1.1.1, 1.3.1 | Untagged PDF | Known limit |

## GLPI itself (not worked around)

| Finding | Criterion |
|---|---|
| No level 1 heading on pages | 1.3.1 |
| Item name and status banner lack contrast in the default light theme | 1.4.3 |
| 22 px small buttons and massive action checkboxes | 2.5.8 |
| Entity drop-down overflowing at 320 px | 1.4.10 |

## Automated checks

The CI page crawl runs axe-core on the plugin screens. Signature pages need a link:
`tests/Unit/AccessibilityTemplatesTest.php` checks their main markers without a browser.
