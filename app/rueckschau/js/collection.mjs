const version = new URL(import.meta.url).search
const { button, count, day, get, guard, h, icon, iconButton, image, post, range, say, time } = await import(`./ui.mjs${version}`)
const { compare } = await import(`./compare.mjs${version}`)
const { forget } = await import(`./home.mjs${version}`)
const { view } = await import(`./viewer.mjs${version}`)

const HINTS = {
	picks: 'Your best photos, without repeats.',
	best: 'The best photo of every motif.',
	all: 'Every photo of this collection.',
	rejected: 'These photos stay out of the picks. The files stay.',
}
const TABS = { picks: 'Picks', best: 'Best', all: 'All shots', rejected: 'Rejected' }
const AGAINST = { mine: 'rejected', like: 'rejected', reject: 'mine' }
const FLAG = { mine: 'mine', like: 'liked', reject: 'rejected' }

/**
 * The data of one collection and what the user does with it. The page, the
 * comparison and the full screen share it, so a photo has one state.
 */
class Collection {
	constructor(data) {
		this.fill(data)
		this.tab = 'picks'
		this.byMotif = false
		this.uncertain = data.show_uncertain
		this.open = null
		this.selected = new Set()
	}

	fill(data) {
		this.data = data
		this.photos = new Map(data.photos.map((photo) => [photo.fileid, Object.assign(this.photos?.get(photo.fileid) ?? {}, photo)]))
		this.motifs = new Map(data.motifs.map((motif) => [motif.id, motif]))
		this.motifOf = new Map(data.motifs.flatMap((motif) => motif.shots.map((id) => [id, motif])))
		this.picks = new Set(data.picks)
		this.unsure = new Set(data.uncertain)
		this.added = new Set(data.added)
		this.seen = new Set(data.seen)
	}

	async reload() {
		this.fill(await get(`collections/${this.data.id}`))
	}

	photo(id) {
		return this.photos.get(id)
	}

	shots(id) {
		return (this.motifOf.get(id)?.shots ?? [id]).map((shot) => this.photo(shot))
	}

	suggested(id) {
		return this.motifOf.get(id)?.suggested === id
	}

	isNew(id) {
		const motif = this.motifOf.get(id)
		return motif?.shown.includes(id) && !this.seen.has(id) && !this.photo(id).mine && this.isPick(motif)
	}

	isPick(motif) {
		return this.picks.has(motif.id) || motif.shown.some((id) => this.photo(id).mine)
	}

	list(tab = this.tab, uncertain = this.uncertain) {
		const motifs = [...this.motifs.values()]
		const ids = {
			picks: () => motifs.filter((motif) => this.isPick(motif)).flatMap((motif) => motif.shown),
			best: () => motifs.flatMap((motif) => motif.shown),
			all: () => motifs.flatMap((motif) => motif.shots),
			rejected: () => [...this.photos.values()].filter((photo) => photo.rejected).map((photo) => photo.fileid),
		}[tab]()
		const more = uncertain && tab !== 'rejected' ? [...this.unsure].filter((id) => !this.photo(id).rejected) : []
		return this.sort([...ids, ...more])
	}

	/**
	 * By time. A photo without a time stands at the end of its day, one
	 * without a day next to a photo of its motif, else at the end.
	 */
	sort(ids) {
		const photos = [...new Set(ids)].map((id) => this.photo(id))
		const key = (photo) => photo.taken ?? `${photo.day} 99`
		const sorted = photos.filter((photo) => photo.day).sort((a, b) => key(a).localeCompare(key(b)) || a.fileid - b.fileid)
		for (const photo of photos.filter((one) => !one.day)) {
			const near = sorted.findLastIndex((one) => one.motif === photo.motif && photo.motif !== null)
			sorted.splice(near < 0 ? sorted.length : near + 1, 0, photo)
		}
		return sorted
	}

	/**
	 * Decide on photos and return a function that takes it back.
	 */
	async decide(what, on, ids) {
		const lost = on && AGAINST[what] ? ids.filter((id) => this.photo(id)[AGAINST[what]]) : []
		const changed = ids.filter((id) => this.photo(id)[FLAG[what]] !== on)
		await this.send(what, on, changed)
		return async () => {
			await this.send(what, !on, changed)
			if (lost.length) {
				await this.send(AGAINST[what] === 'mine' ? 'mine' : 'reject', true, lost)
			}
		}
	}

	/**
	 * The page changes one motif by itself. It asks for the whole collection
	 * when other motifs or the new picks for the album can change too.
	 */
	async send(what, on, ids) {
		if (!ids.length) {
			return
		}
		const motifs = new Set(ids.map((id) => this.motifOf.get(id)))
		const motif = motifs.size === 1 ? [...motifs][0] : null
		const answer = await post('decide', { what, on, ids, shots: motif?.shots ?? [] })
		for (const id of answer.done) {
			const photo = this.photo(id)
			photo[FLAG[what]] = on
			if (on && AGAINST[what]) {
				photo[AGAINST[what]] = false
			}
		}
		if (motifs.size > 1 || what === 'like' || this.data.album) {
			await this.reload()
		} else if (motif) {
			Object.assign(motif, answer.motif)
		}
	}

	async belongs(ids, on) {
		await post('decide', { what: 'belongs', on, ids, id: this.data.id })
		await this.reload()
		return () => this.belongs(ids, !on)
	}
}

const why = (state, photo) => {
	if (photo.day) {
		return `The file name says ${day(photo.day)}. The capture time is missing.`
	}
	const near = state.list('all', false).find((one) => one.motif === photo.motif && one.taken)
	return near ? `No date. It looks like your photo from ${time(near)}.` : 'No date.'
}

export const collection = async (id) => {
	const state = new Collection(await get(`collections/${id}`))
	const node = h('div')
	const tiles = new Map()
	const noun = { trip: 'trip', place: 'place', people: 'collection', year: 'year' }[state.data.by]
	let last = null

	const act = async (work, text) => {
		try {
			const undo = await work()
			draw()
			say(typeof text === 'function' ? text() : text, undo && (() => act(async () => { await undo() }, 'Undone.')))
			return true
		} catch (error) {
			say(error.message)
			return false
		}
	}

	const actions = {
		reject: (photo) => act(() => state.decide('reject', !photo.rejected, [photo.fileid]), () => {
			if (!photo.rejected) {
				return 'Back in the choice.'
			}
			const motif = state.motifOf.get(photo.fileid)
			return !motif || motif.shots.length === 1
				? 'Rejected. The file stays.'
				: motif.shown.length ? 'Rejected. The next best shot takes its place. The file stays.' : 'Rejected. This motif leaves the picks. The file stays.'
		}),
		mine: (photo) => act(() => state.decide('mine', !photo.mine, [photo.fileid]), () => {
			const shown = state.motifOf.get(photo.fileid)?.shown.length ?? 1
			return !photo.mine ? 'No longer your pick.' : shown > 1 ? `${shown} shots of this motif are your picks.` : 'Your pick replaces the suggestion.'
		}),
		like: (photo) => act(() => state.decide('like', !photo.liked, [photo.fileid]), () => photo.liked ? 'Marked as favorite.' : 'No longer a favorite.'),
		belongs: (ids, on) => act(() => state.belongs(ids, on), on ? `Added to this ${noun}. The file does not change.` : `Removed from this ${noun}. The date is uncertain again.`),
		compare: (photo) => {
			if (!state.list().some((one) => one.fileid === photo.fileid)) {
				state.tab = 'all'
			}
			open(photo.fileid)
		},
		suggestion: (motif) => act(() => state.decide('mine', false, motif.shots.filter((shot) => state.photo(shot).mine)), 'The suggestion is back.'),
		why: (photo) => why(state, photo),
		noun,
	}

	const open = (photo) => {
		state.open = photo === null || state.open?.at === photo ? null : { at: photo, current: photo }
		draw()
		node.querySelector('.compare')?.scrollIntoView({ block: 'start' })
	}

	const full = (photo) => view(state, order().map((one) => one.fileid), photo.fileid, actions, (at) => {
		draw()
		const tile = node.querySelector(`[data-id="${at}"]`)
		tile?.scrollIntoView({ block: 'nearest' })
		tile?.querySelector('.open')?.focus({ preventScroll: true })
	})

	const tag = (photo) => {
		const [kind, symbol, text] = photo.rejected ? ['bad', 'close', 'Rejected']
			: photo.mine ? ['own', 'flag', 'My pick']
			: state.unsure.has(photo.fileid) ? ['unsure', 'question', 'Date uncertain']
			: state.isNew(photo.fileid) ? ['fresh', 'spark', 'New']
			: state.tab === 'all' && state.byMotif && state.suggested(photo.fileid) ? ['fresh', 'spark', 'Suggested'] : []
		return kind && h(`span.tag.${kind}`, kind === 'unsure' ? { title: why(state, photo) } : {}, icon(symbol), h('b', {}, text))
	}

	const pills = (photo) => {
		const id = photo.fileid
		const shots = state.shots(id).length
		return h('div.pills', {},
			photo.rejected ? iconButton('', 'undo', 'Take back', () => actions.reject(photo))
				: state.unsure.has(id) ? [
					iconButton('', 'check', `Belongs to this ${noun}`, () => actions.belongs([id], true)),
					iconButton('', 'close', 'Reject', () => actions.reject(photo)),
				]
				: [state.added.has(id) && iconButton('', 'close', `Remove from this ${noun}`, () => actions.belongs([id], false)),
					shots > 1 && !(state.tab === 'all' && state.byMotif) && button('', 'stack', String(shots), () => open(id), { 'aria-label': `Compare ${shots} shots`, title: `Compare ${shots} shots`, 'aria-expanded': String(state.open?.at === id) })],
		)
	}

	const choose = (photo, event) => {
		const ids = order().map((one) => one.fileid)
		const from = ids.indexOf(last)
		const to = ids.indexOf(photo.fileid)
		const range = event.shiftKey && from >= 0 ? ids.slice(Math.min(from, to), Math.max(from, to) + 1) : [photo.fileid]
		const on = event.target.checked
		range.forEach((id) => on ? state.selected.add(id) : state.selected.delete(id))
		last = photo.fileid
		range.length > 1 ? draw() : bar.replaceChildren(...tools())
	}

	const tile = (photo) => {
		const id = photo.fileid
		const kind = photo.rejected ? 'rejected' : photo.mine ? 'mine' : state.unsure.has(id) ? 'unsure' : state.isNew(id) ? 'fresh' : ''
		const key = [kind, photo.liked, state.selected.has(id), state.open?.at === id, state.tab, state.byMotif, state.shots(id).length, state.added.has(id), state.suggested(id)].join()
		if (tiles.get(id)?.key !== key) {
			const shots = state.shots(id)
			const name = `the photo from ${time(photo)}${shots.length > 1 ? `, shot ${shots.indexOf(photo) + 1} of ${shots.length}` : ''}`
			tiles.set(id, { key, node: h('li.tile', { 'data-id': id, class: `${kind} ${state.open?.at === id ? 'opened' : ''}` },
				h('button.open', { type: 'button', 'aria-label': `Open ${name} in full screen`, click: () => full(photo) }, image(id)),
				h('label.check', {}, h('input', { type: 'checkbox', checked: state.selected.has(id), 'aria-label': `Select ${name}`, click: (event) => choose(photo, event) }), h('i', {}, icon('check'))),
				photo.liked && h('span.liked', { role: 'img', 'aria-label': 'Favorite' }, icon('star')),
				tag(photo), pills(photo)) })
		}
		return tiles.get(id).node
	}

	const panel = () => h('li.compare', {}, compare(state, actions, () => open(null), draw))
	const grid = (list) => {
		const at = list.findIndex((photo) => photo.fileid === state.open?.at)
		return h('ul.grid', {}, list.map((photo, n) => [tile(photo), n === at && panel()]))
	}

	const groups = () => {
		const list = state.list()
		if (state.tab !== 'all' || !state.byMotif) {
			return [...Map.groupBy(list, (photo) => photo.day ?? '')].map(([date, photos]) => ({ title: date ? day(date) : 'No date', photos }))
		}
		const many = [...Map.groupBy(list, (photo) => photo.motif ?? -photo.fileid).values()]
		const single = many.filter((photos) => photos.length === 1).flat()
		return [
			...many.filter((photos) => photos.length > 1).map((photos) => ({ title: time(photos[0]), photos, motif: true })),
			...(single.length ? [{ title: 'Single photos', photos: single }] : []),
		]
	}
	const order = () => groups().flatMap(({ photos }) => photos)

	const tools = () => {
		const chosen = [...state.selected].filter((id) => state.photo(id))
		if (chosen.length) {
			const done = (work, text) => async () => {
				if (await act(work, text)) {
					state.selected.clear()
					draw()
				}
			}
			const unsure = chosen.filter((id) => state.unsure.has(id))
			return [
				iconButton('.quiet', 'close', 'Clear the selection', () => { state.selected.clear(); draw() }),
				h('b', { role: 'status' }, `${chosen.length} selected`), h('span.space'),
				unsure.length > 0 && button('', 'check', `Belongs to this ${noun}`, done(() => state.belongs(unsure, true), `${count(unsure.length, 'photo')} added to this ${noun}.`)),
				state.tab === 'rejected' ? button('', 'undo', 'Take back', done(() => state.decide('reject', false, chosen), `${count(chosen.length, 'photo')} back in the choice.`)) : button('', 'close', 'Reject', done(() => state.decide('reject', true, chosen), `${count(chosen.length, 'photo')} rejected. The files stay.`)),
				button('', null, 'Add to album', guard(() => toAlbum(chosen))),
				button('.primary', 'star', 'Favorite', done(() => state.decide('like', true, chosen), `${count(chosen.length, 'photo')} marked as favorite.`)),
			].filter(Boolean)
		}
		const gone = state.list('rejected').length
		if (!gone && state.tab === 'rejected') {
			state.tab = 'picks'
		}
		const unsure = [...state.unsure].filter((id) => !state.photo(id).rejected).length
		const change = (values) => () => { Object.assign(state, values, { open: null }); draw(); node.closest('#app-content').scrollTop = 0 }
		return [
			h('div.tabs', { role: 'group', 'aria-label': 'View' }, Object.entries(TABS).filter(([tab]) => tab !== 'rejected' || gone).map(([tab, text]) =>
				button('', null, `${text} ${state.list(tab, false).length.toLocaleString('en')}`, change({ tab }), { 'aria-pressed': String(state.tab === tab) }))),
			h('span.space'),
			unsure > 0 && state.tab !== 'rejected' && h('label.choice', {}, h('input', { type: 'checkbox', checked: state.uncertain, change: (event) => change({ uncertain: event.target.checked })() }), `Uncertain photos ${unsure}`),
			state.tab === 'all' && h('div.tabs', { role: 'group', 'aria-label': 'Group by' }, [['By day', false], ['By motif', true]].map(([text, byMotif]) =>
				button('', null, text, change({ byMotif }), { 'aria-pressed': String(state.byMotif === byMotif) }))),
		].filter(Boolean)
	}

	const toAlbum = async (ids) => {
		const names = await get('albums')
		const input = h('input', { type: 'text', list: 'rueckschau-albums', maxlength: 64, required: true, value: state.data.title, 'aria-label': 'Name of the album' })
		const failed = h('p', { role: 'alert' })
		const dialog = h('dialog.ask', { close: () => dialog.remove() }, h('form', {
			submit: async (event) => {
				event.preventDefault()
				event.submitter.disabled = true
				try {
					const { added } = await post('albums', { name: input.value, ids })
					state.selected.clear()
					dialog.close()
					draw()
					say(added ? `${count(added, 'photo')} added to “${input.value}”.` : `Already in “${input.value}”.`)
				} catch (error) {
					failed.textContent = error.message
					event.submitter.disabled = false
				}
			},
		}, h('h2', {}, `Add ${count(ids.length, 'photo')} to an album`), input, h('datalist', { id: 'rueckschau-albums' }, names.map((name) => h('option', { value: name }))), failed,
		h('div.buttons', {}, button('.quiet', null, 'Cancel', () => dialog.close()), h('button.primary', { type: 'submit' }, 'Add'))))
		node.append(dialog)
		dialog.showModal()
	}

	const saved = h('small')
	const summary = h('small')
	let result = ''
	const save = button('.primary', null, '', guard(() => act(async () => {
		const { album, added } = await post(`collections/${state.data.id}/album`, {})
		forget()
		await state.reload()
		result = `${count(added, 'photo')} added to the album “${album}”.`
	}, () => result)))

	const hide = button('.quiet', null, state.data.hidden ? 'Show in Rückschau' : 'Hide', guard(async () => {
		await post(`collections/${state.data.id}/hidden`, { on: !state.data.hidden })
		forget()
		window.location.hash = '#/'
	}))
	hide.hidden = state.data.growing && !state.data.hidden

	const bar = h('div.bar')
	const hint = h('p.hint')
	const body = h('div')
	const dates = state.data.by === 'people' ? '' : `${range(state.data.start, state.data.end)} · `
	const fresh = () => state.list('picks', false).filter((photo) => state.isNew(photo.fileid)).length

	const draw = () => {
		const focus = document.activeElement?.closest?.('.tile')?.dataset.id
		if (state.open && !state.list().some((photo) => photo.fileid === state.open.at)) {
			const at = state.motifOf.get(state.open.at)?.shown[0]
			state.open = state.list().some((photo) => photo.fileid === at) ? { ...state.open, at } : null
		}
		bar.replaceChildren(...tools())
		summary.textContent = `${dates}${fresh() ? count(fresh(), 'new pick') : 'no new picks'}`
		saved.textContent = state.data.album ? `Album “${state.data.album}”` : ''
		save.lastChild.textContent = state.data.album ? `Add ${count(state.data.album_new, 'new pick')} to the album` : 'Save picks as album'
		save.hidden = state.data.album !== null && !state.data.album_new
		hint.textContent = [
			HINTS[state.tab],
			state.tab === 'picks' && fresh() > 0 && 'A blue frame marks new picks.',
			state.uncertain && state.unsure.size > 0 && state.tab !== 'rejected' && 'A yellow frame marks uncertain photos. They join no album until you confirm them.',
		].filter(Boolean).join(' ')
		const parts = groups()
		body.replaceChildren(...(parts.length ? [] : [h('p.empty', {}, 'No photos here.')]), ...parts.map(({ title, photos, motif }) => h('section.group', {},
			h('header', {}, h('h2', {}, title), motif && [h('small', {}, count(photos.length, 'shot')), button('.quiet', 'stack', 'Compare', () => open(photos.at(-1).fileid))]),
			grid(photos))))
		if (focus) {
			body.querySelector(`[data-id="${focus}"] .open`)?.focus({ preventScroll: true })
		}
	}

	const keys = (event) => {
		if (!state.open || event.target.closest('input, dialog, .pswp') || event.ctrlKey || event.metaKey || event.altKey) {
			return
		}
		const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key]
		const shots = state.shots(state.open.at)
		const next = shots[shots.findIndex((shot) => shot.fileid === state.open.current) + step]
		if (event.key === 'Escape') {
			open(null)
		} else if (step && next) {
			event.preventDefault()
			state.open.current = next.fileid
			draw()
		}
	}

	node.append(
		h('header.top', {}, h('a.button.quiet', { href: '#/', 'aria-label': 'Back to Rückschau' }, icon('back')),
			h('div', {}, h('h1', {}, state.data.title), summary, saved), hide, save),
		bar, hint, body)
	draw()
	document.addEventListener('keydown', keys)
	return {
		node,
		title: state.data.title,
		close: () => {
			document.removeEventListener('keydown', keys)
			const ids = state.list('picks', false).filter((photo) => state.isNew(photo.fileid)).map((photo) => photo.fileid)
			return ids.length ? post('seen', { ids }).catch(() => {}) : null
		},
	}
}
