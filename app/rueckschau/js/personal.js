document.addEventListener('DOMContentLoaded', () => {
	document.querySelectorAll('#rueckschau [data-add], #rueckschau [data-remove]').forEach((button) => { button.hidden = false })
})

const empty = (row) => {
	row.querySelectorAll('input').forEach((input) => { input.value = '' })
	row.querySelector('.error')?.remove()
}

document.addEventListener('click', (event) => {
	const rows = [...document.querySelectorAll('#rueckschau fieldset')]
	const last = rows[rows.length - 1]
	const row = event.target.closest('#rueckschau [data-remove]')?.closest('fieldset')
	if (event.target.closest('#rueckschau [data-add]')) {
		const blank = last.cloneNode(true)
		empty(blank)
		last.after(blank)
		blank.querySelector('input').focus()
	} else if (row && rows.length > 1) {
		row.remove()
	} else if (row) {
		empty(row)
	}
})
