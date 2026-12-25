const root = () => document.querySelector('#rueckschau-photos')
const all = (selector) => [...root().querySelectorAll(selector)]
const boxes = (state = '') => all(`.grid input:not(:disabled)${state}`)
const dav = (path) => window.OC.linkToRemote('dav') + '/files/' + window.OC.getCurrentUser().uid + window.OC.encodePath(path)

const fileInfo = (link, index) => {
	const { fileid, path, mime, etag } = link.dataset
	const caption = link.parentElement.querySelector('.goes, .stays')?.textContent.trim()
	const position = `#${index}`
	return {
		fileid: Number(fileid),
		filename: path + position,
		source: dav(path) + position,
		basename: [caption, path.split('/').pop()].filter(Boolean).join(': '),
		mime,
		etag,
		hasPreview: true,
		permissions: 'G',
	}
}

const count = () => {
	const number = boxes(':checked').length
	all('[data-count]').forEach((node) => { node.textContent = `${number} selected` })
	all('[data-number]').forEach((node) => { node.textContent = ` ${number}` })
	all('[data-all]').forEach((node) => {
		node.textContent = node.disabled ? `Loading, ${boxes().length} so far` : 'Select all'
		node.hidden = number === boxes().length && !root().querySelector('.more')
	})
}

const page = async (url) => {
	const answer = await fetch(url)
	if (!answer.ok) {
		throw new Error(answer.status)
	}
	return new DOMParser().parseFromString(await answer.text(), 'text/html')
}

const complain = (text) => {
	toast([Object.assign(document.createElement('p'), { className: 'notice error', textContent: text })])
}

const toast = (notices) => {
	const place = root().querySelector('.notices')
	const close = Object.assign(document.createElement('button'), { type: 'button', className: 'quiet', textContent: 'Close' })
	close.addEventListener('click', () => {
		place.replaceChildren()
		root().querySelector('.tabs [aria-current]').focus({ preventScroll: true })
	})
	place.classList.add('toast')
	place.replaceChildren(...notices)
	place.lastElementChild?.append(close)
	place.focus({ preventScroll: true })
}

let loading = null
const more = () => {
	const next = root().querySelector('.more')
	if (!next) {
		return Promise.resolve()
	}
	loading ??= page(next.querySelector('a').href).then((found) => {
		if (root().querySelector('[data-all]').disabled) {
			found.querySelectorAll('.grid input:not(:disabled)').forEach((box) => { box.checked = true })
		}
		found.querySelectorAll('#photos section').forEach((section) => {
			const last = all('#photos section').pop()
			if (last?.dataset.day === section.dataset.day) {
				last.querySelector('.grid').append(...section.querySelectorAll('li'))
			} else {
				root().querySelector('#photos').append(section)
			}
		})
		const after = found.querySelector('.more')
		after ? next.replaceWith(after) : next.remove()
		watch()
		count()
	}).finally(() => { loading = null })
	return loading
}

const extend = () => more().catch(() => complain('More photos could not load. Use the button at the end to try again.'))

const select = async (button) => {
	button.disabled = true
	boxes().forEach((box) => { box.checked = true })
	count()
	try {
		while (button.disabled && root().querySelector('.more')) {
			await more()
		}
	} catch {
		complain('Some photos could not load. Only the loaded ones are selected.')
	} finally {
		button.disabled = false
		count()
	}
}

const clear = () => {
	all('[data-all]').forEach((button) => { button.disabled = false })
	boxes(':checked').forEach((box) => { box.checked = false })
	count()
}

let observer = null

const watch = () => {
	observer?.disconnect()
	const next = root().querySelector('.more')
	if (next) {
		observer = new IntersectionObserver((entries) => {
			if (entries.some((entry) => entry.isIntersecting)) {
				observer.disconnect()
				extend()
			}
		}, { root: root().parentElement, rootMargin: '1500px' })
		observer.observe(next)
	}
}

const view = (link) => {
	let shown = 0
	const next = () => {
		const files = all('a[data-path]').map(fileInfo).slice(shown)
		shown += files.length
		return files
	}
	const list = next()
	window.OCA.Viewer.open({
		fileInfo: list[all('a[data-path]').indexOf(link)],
		list,
		enableSidebar: false,
		canLoop: false,
		loadMore: async () => {
			const loaded = next()
			if (loaded.length > 0) {
				return loaded
			}
			await more().catch(() => {})
			return next()
		},
	})
}

const send = async (form, action) => {
	const address = form.getAttribute('action')
	const chosen = boxes(':checked')
	const total = { act: action, done: 0, deleted: 0, known: 0 }
	const why = {}
	const album = root().querySelector('[name=album]').value
	all('[data-all]').forEach((button) => { button.disabled = false })
	const buttons = all('.bar button')
	buttons.forEach((button) => { button.disabled = true })
	try {
		while (chosen.length > 0) {
			const part = chosen.splice(0, 50)
			const answer = await fetch(address, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', requesttoken: window.OC.requestToken },
				body: JSON.stringify({ action, album, ids: part.map((box) => Number(box.value)) }),
			})
			if (!answer.ok) {
				throw new Error(answer.status)
			}
			const { query, stay } = await answer.json()
			if (query.error) {
				total.error = query.error
				total.done || delete total.act
				break
			}
			for (const key of ['done', 'deleted', 'known']) {
				total[key] += query[key] ?? 0
			}
			if (query.album) {
				total.album = query.album
			}
			for (const [key, number] of Object.entries(query.why)) {
				why[`why[${key}]`] = (why[`why[${key}]`] ?? 0) + number
			}
			part.forEach((box) => {
				const tile = box.closest('li')
				const refused = stay.includes(Number(box.value))
				box.checked = false
				if (!refused && action === 'favorite') {
					tile.classList.add('favorite')
				} else if (!refused && action !== 'album') {
					const day = tile.closest('section')
					tile.remove()
					day.querySelector('li') ?? day.remove()
				}
			})
			count()
		}
		const url = new URL(address, window.location)
		Object.entries({ ...total, ...why }).forEach(([key, value]) => url.searchParams.set(key, value))
		if (total.error === 'gone') {
			window.location = url
			return
		}
		const found = await page(url)
		toast([...found.querySelectorAll('.notices > *')])
		root().querySelector('.tabs').replaceWith(found.querySelector('.tabs'))
		const empty = found.querySelector('.state')
		if (empty) {
			root().querySelector('.more')?.remove()
			root().querySelector('#photos').replaceWith(empty)
		}
	} catch {
		complain('Nextcloud did not answer. Reload the page to see what is done.')
	} finally {
		buttons.forEach((button) => { button.disabled = false })
		all('.bar details').forEach((menu) => { menu.open = false })
	}
}

document.addEventListener('DOMContentLoaded', () => {
	if (root()?.querySelector('#photos')) {
		count()
		watch()
	}
})

document.addEventListener('change', (event) => {
	if (event.target.matches('#rueckschau-photos .grid input')) {
		boxes(':checked').length > 0 ? count() : clear()
	}
})

document.addEventListener('submit', (event) => {
	if (event.target.id === 'photos' && event.submitter) {
		event.preventDefault()
		send(event.target, event.submitter.value)
	} else if (root()?.contains(event.target)) {
		event.target.dataset.sent && event.preventDefault()
		event.target.dataset.sent = true
	}
})

window.addEventListener('pageshow', (event) => {
	event.persisted && root()?.querySelector('form[data-sent]') && window.location.reload()
})

document.addEventListener('click', (event) => {
	if (!root()?.contains(event.target)) {
		return
	}
	all('details.menu[open]').forEach((menu) => { menu.open = menu.contains(event.target) })
	const button = event.target.closest('[data-all]')
	button && select(button)
	event.target.closest('[data-none]') && clear()
	if (event.target.closest('.more a')) {
		event.preventDefault()
		extend()
	}
	const link = event.target.closest('a[data-path]')
	if (!link || event.ctrlKey || event.metaKey || event.shiftKey) {
		return
	}
	const box = link.closest('li').querySelector('input')
	if (boxes(':checked').length > 0) {
		event.preventDefault()
		box.disabled || box.click()
	} else if (window.OCA?.Viewer) {
		event.preventDefault()
		view(link)
	}
})

document.addEventListener('keydown', (event) => {
	if (event.key !== 'Escape' || !root()) {
		return
	}
	const menu = root().querySelector('details.menu[open]')
	if (menu) {
		menu.open = false
		menu.querySelector('summary').focus()
	} else {
		clear()
	}
})
