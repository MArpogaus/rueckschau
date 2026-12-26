const KEPT = 'rueckschau-saved'
const find = (selector) => document.querySelector(`#rueckschau ${selector}`)
const rows = () => [...document.querySelectorAll('#rueckschau fieldset')]

const empty = (row) => {
	row.querySelectorAll('input').forEach((input) => { input.value = '' })
	row.querySelector('.error')?.remove()
}

const paragraph = (className, textContent) => Object.assign(document.createElement('p'), { className, textContent })

const say = (kind, text) => {
	find('[data-saved]').replaceChildren()
	find('[data-failed]').replaceChildren()
	find(`[data-${kind}]`).append(paragraph(kind === 'failed' ? 'notice error' : 'notice', text))
}

const mark = (errors) => {
	const filled = rows().filter((row) => row.querySelector('[name="name[]"]').value.trim() !== '')
	for (const [key, text] of Object.entries(errors)) {
		const row = filled[Number(key.split('.')[1])]
		if (key === 'scopes') {
			rows()[0].before(paragraph('error', text))
		} else if (key === 'people') {
			find('#rueckschau-people').after(paragraph('error', `${text[0].toUpperCase()}${text.slice(1)}.`))
		} else if (row) {
			row.append(paragraph('error', text))
		}
	}
}

const save = async (form) => {
	const button = form.querySelector('[type=submit]')
	button.disabled = true
	document.querySelectorAll('#rueckschau .error').forEach((node) => node.remove())
	try {
		const answer = await fetch(form.action, { method: 'POST', body: new URLSearchParams(new FormData(form)) })
		const { errors } = await answer.json()
		if (Object.keys(errors).length === 0) {
			const text = 'Saved.'
			if (form.querySelector('[name="group[]"]:checked')) {
				sessionStorage.setItem(KEPT, text)
				window.location.reload()
				return
			}
			say('saved', text)
		} else {
			mark(errors)
			say('failed', 'Nothing is saved. Fix the marked entries.')
		}
	} catch {
		say('failed', 'Nextcloud did not answer. Try to save again.')
	} finally {
		button.disabled = false
	}
}

document.addEventListener('DOMContentLoaded', () => {
	const kept = sessionStorage.getItem(KEPT)
	if (kept && find('[data-saved]')) {
		sessionStorage.removeItem(KEPT)
		say('saved', kept)
	}
})

document.addEventListener('submit', (event) => {
	if (event.target.matches('#rueckschau form')) {
		event.preventDefault()
		save(event.target)
	}
})

document.addEventListener('click', (event) => {
	const last = rows().at(-1)
	const row = event.target.closest('#rueckschau [data-remove]')?.closest('fieldset')
	if (event.target.closest('#rueckschau [data-add]')) {
		const blank = last.cloneNode(true)
		empty(blank)
		blank.setAttribute('aria-label', 'New collection')
		blank.querySelector('[data-remove]').setAttribute('aria-label', 'Remove the new collection')
		last.after(blank)
		blank.querySelector('input').focus()
	} else if (row && rows().length > 1) {
		row.remove()
	} else if (row) {
		empty(row)
	}
})
