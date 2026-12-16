document.addEventListener('click', (event) => {
	const add = event.target.closest('#rueckschau [data-add]')
	const remove = event.target.closest('#rueckschau [data-remove]')
	if (add) {
		const blank = document.querySelector('#rueckschau tr[data-blank]')
		const row = blank.cloneNode(true)
		row.querySelectorAll('input').forEach((input) => { input.value = '' })
		blank.after(row)
		blank.removeAttribute('data-blank')
		row.querySelector('input').focus()
	} else if (remove) {
		const rows = document.querySelectorAll('#rueckschau tbody tr:not(.error)')
		const row = remove.closest('tr')
		if (rows.length > 1) {
			const next = row.nextElementSibling
			if (next && next.classList.contains('error')) {
				next.remove()
			}
			if (row.hasAttribute('data-blank')) {
				row.previousElementSibling.setAttribute('data-blank', '')
			}
			row.remove()
		} else {
			row.querySelectorAll('input').forEach((input) => { input.value = '' })
		}
	}
})
