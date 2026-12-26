const version = new URL(import.meta.url).search
const { button, count, get, guard, h, icon, image, post, say, time } = await import(`./ui.mjs${version}`)
const { compare, FLAWS } = await import(`./compare.mjs${version}`)

const KINDS = [['', 'All'], ['identical', 'Identical files'], ['smaller', 'Smaller versions']]
const ticks = { copies: new Map(), shots: new Map() }
const size = (bytes) => !bytes ? '0 KB' : bytes < 1e6 ? `${Math.max(1, Math.round(bytes / 1e3))} KB` : `${(bytes / 1e6).toFixed(1)} MB`

const trash = async (what, ids, noun, after) => {
	const done = await post('cleanup/trash', { what, ids })
	const stayed = Object.keys(done.refused).length
	const text = [
		done.trashed.length || !stayed ? `${count(done.trashed.length, noun)} moved to the trash of Nextcloud.` : '',
		stayed ? `${stayed} stayed: ${done.why.join(', ')}.` : '',
		done.deleted.length ? `${done.deleted.length} gone for good: the trash could not keep them.` : '',
	].filter(Boolean).join(' ')
	say(text, done.trashed.length ? async () => {
		const { back } = await post('cleanup/restore', { ids: done.trashed, marked: done.marked })
		say(back.length === done.trashed.length ? 'Undone.' : `Restored ${back.length} of ${done.trashed.length}. The others are not in the trash any more.`)
		after()
	} : null)
	after()
}

const pair = (one, change) => {
	const on = !one.why && ticks.copies.get(one.id) !== false
	const mark = h('span.tag', {}, icon(one.why ? 'lock' : 'trash'), one.why ? 'Stays' : on ? 'To trash' : 'Stays too')
	const node = h('li.pair', { class: on ? '' : 'kept' },
		h('figure', {}, h('a.tile', { href: window.OC.generateUrl(`/f/${one.keeper}`), target: '_blank', rel: 'noopener' }, image(one.keeper, 'File that stays'), h('span.tag.good', {}, icon('check'), 'Stays')), h('figcaption', {}, one.keeper_path)),
		icon('right'),
		h('figure', {}, h('div.tile.going', {}, image(one.id, 'Copy'),
			!one.why && h('label.check', {}, h('input', { type: 'checkbox', checked: on, 'aria-label': `Move ${one.path} to the trash`, change: (event) => {
				node.classList.toggle('kept', !event.target.checked)
				mark.lastChild.textContent = event.target.checked ? 'To trash' : 'Stays too'
				ticks.copies.set(one.id, event.target.checked)
				change(one.id, event.target.checked)
			} }), h('i', {}, icon('check'))), mark), h('figcaption', {}, one.path)),
		h('p', {}, `${one.kind === 'identical' ? 'Identical file' : 'Smaller version of the same photo'}, ${size(one.size)}.`,
			one.why ? ` It stays: ${one.why}.` : one.liked ? ' The copy is a favorite. The mark moves to the file that stays.' : ''))
	return node
}

const wait = (body) => body.replaceChildren(h('p.empty', { role: 'status' }, 'Loading …'))

const next = (left, text, click) => left ? h('p.hint', {}, `${left.toLocaleString('en')} more ${text}. `, button('', null, 'Show the next ones', click)) : ''

const copies = async (body, refresh, kind = '', skip = 0) => {
	const show = (value, from = 0) => { wait(body); return copies(body, refresh, value, from).catch((error) => say(error.message)) }
	const { groups, left } = await get(`cleanup/copies?kind=${kind}&skip=${skip}`)
	if (skip && !groups.length) {
		return show(kind)
	}
	const shown = groups.reduce((sum, { pairs }) => sum + pairs.length, 0)
	body.replaceChildren(
		h('div.tabs', { role: 'group', 'aria-label': 'Kind' }, KINDS.map(([value, text]) => button('', null, text, () => show(value), { 'aria-pressed': String(value === kind) }))),
		...groups.map(({ title, pairs }) => {
			const chosen = new Map(pairs.filter((one) => !one.why && ticks.copies.get(one.id) !== false).map((one) => [one.id, one.size]))
			const go = button('.error', 'trash', '', guard(() => trash('copies', [...chosen.keys()], 'file', () => { show(kind, skip); refresh() })))
			const update = () => {
				go.lastChild.textContent = `Trash ${count(chosen.size, 'file')} · ${size([...chosen.values()].reduce((a, b) => a + b, 0))}`
				go.disabled = !chosen.size
			}
			update()
			const sizes = new Map(pairs.map((one) => [one.id, one.size]))
			return h('section', {}, h('header.batch', {}, h('h2', {}, title), h('small', {}, pairs.length === 1 ? '1 copy' : `${pairs.length} copies`), h('span.space'), go),
				h('ul.pairs', {}, pairs.map((one) => pair(one, (id, on) => { on ? chosen.set(id, sizes.get(id)) : chosen.delete(id); update() }))))
		}),
		groups.length ? '' : h('p.empty', {}, 'No duplicates left.'),
		next(left, left === 1 ? 'copy' : 'copies', () => show(kind, skip + shown)),
	)
}

const scene = ({ best, shots }, done) => {
	const chosen = new Set(shots.filter((shot) => shot.fileid !== best && !shot.why && !shot.mine && (ticks.shots.get(shot.fileid) ?? (!shot.liked && shot.flaws.length))).map((shot) => shot.fileid))
	const go = button('.error', 'trash', '', guard(() => trash('shots', [...chosen], 'shot', done)))
	const update = () => {
		go.lastChild.textContent = `Trash ${count(chosen.size, 'shot')}`
		go.disabled = !chosen.size
	}
	update()
	const ids = shots.map((shot) => shot.fileid)
	const byId = new Map(shots.map((shot) => [shot.fileid, shot]))
	const motif = { shots: ids, shown: [best] }
	const state = { open: null, photo: (id) => byId.get(id), shots: () => shots, motifOf: new Map(ids.map((id) => [id, motif])), suggested: (id) => id === best }
	const panel = h('div.compare')
	const show = (id) => {
		state.open = id === null || state.open?.current === id ? null : { at: id, current: id }
		draw()
	}
	const draw = () => panel.replaceChildren(...(state.open ? [compare(state, {}, () => show(null), draw)] : []))
	const keep = button('', null, 'Keep all', guard(async () => {
		await post('cleanup/keep', { ids })
		say('All shots stay. This scene does not come back.', async () => { await post('cleanup/keep', { ids, on: false }); say('Undone.'); done() })
		done()
	}))
	return h('section.scene', {}, h('header', {}, h('h2', {}, time(shots[0])), h('small', {}, count(shots.length, 'shot')), h('span.space'), keep, go),
		h('ul.shots', {}, shots.map((shot, n) => {
			const id = shot.fileid
			const name = `the shot from ${time(shot)}, ${n + 1} of ${shots.length}`
			const text = id === best ? 'Best shot, stays' : shot.why ? `Stays: ${shot.why}` : shot.mine ? 'My pick, stays' : shot.flaws.map((flaw) => FLAWS[flaw]).join(', ') || 'About as good'
			const node = h('li', { class: chosen.has(id) ? 'going' : '' }, h('div.tile', {}, h('button.open', { type: 'button', 'aria-label': `Compare ${name}`, click: () => show(id) }, image(id, '', 1024)),
				id !== best && !shot.why && !shot.mine && h('label.check', {}, h('input', { type: 'checkbox', checked: chosen.has(id), 'aria-label': `Move ${name} to the trash`, change: (event) => {
					ticks.shots.set(id, event.target.checked)
					event.target.checked ? chosen.add(id) : chosen.delete(id)
					node.classList.toggle('going', event.target.checked)
					update()
				} }), h('i', {}, icon('check')))),
			h('small', { class: id === best ? 'good' : shot.flaws.length ? 'bad' : '' }, icon(id === best ? 'check' : shot.flaws.length ? 'close' : 'spark'), text))
			return node
		})), panel)
}

const similar = async (body, refresh, skip = 0) => {
	const show = (from) => { wait(body); return similar(body, refresh, from).catch((error) => say(error.message)) }
	const { scenes, left } = await get(`cleanup/shots?skip=${skip}`)
	if (skip && !scenes.length) {
		return show(0)
	}
	const again = () => { show(skip); refresh() }
	body.replaceChildren(
		h('p.hint', {}, 'Optional. Only shots with a clear flaw are marked for the trash. Shots that are about as good stay.'),
		...scenes.map((one) => scene(one, again)),
		scenes.length ? '' : h('p.empty', {}, 'No flawed shots left.'),
		next(left, left === 1 ? 'scene' : 'scenes', () => show(skip + scenes.length)),
	)
}

const folders = (chosen) => {
	const text = h('textarea', { rows: 3, name: 'folders', 'aria-label': 'Folders, one per line' }, chosen.join('\n'))
	return h('details.folders', {}, h('summary', {}, chosen.length ? `Only in ${chosen.join(', ')}` : 'All folders'),
		h('p', {}, 'One folder per line, for example /Photos. Empty means all folders.'), text,
		button('', null, 'Use these folders', guard(async () => {
			const answer = await fetch(window.OC.generateUrl('/apps/rueckschau/folders'), { method: 'POST', headers: { requesttoken: window.OC.requestToken }, body: new URLSearchParams({ folders: text.value }) })
			const { error } = await answer.json()
			error ? say(`${error}.`) : window.dispatchEvent(new Event('hashchange'))
		})))
}

export const cleanup = async (tab = 'copies') => {
	const counts = await get('cleanup')
	const tabs = h('div.tabs', { role: 'group', 'aria-label': 'View' })
	let body = h('div')
	const views = { copies: ['Duplicates', copies], shots: ['Similar shots', similar] }
	let current = views[tab] ? tab : 'copies'
	const refresh = async () => { Object.assign(counts, await get('cleanup').catch(() => ({}))); draw() }
	const draw = () => tabs.replaceChildren(...Object.entries(views).map(([name, [text]]) => button('', null, `${text} ${counts[name].toLocaleString('en')}`, () => {
		current = name
		draw()
		const old = body
		body = h('div')
		old.replaceWith(body)
		wait(body)
		views[name][1](body, refresh).catch((error) => say(error.message))
	}, { 'aria-pressed': String(name === current) })))
	draw()
	await views[current][1](body, refresh)
	return {
		node: h('div', {}, h('header.top', {}, h('a.button.quiet', { href: '#/', 'aria-label': 'Back to Rückschau' }, icon('back')),
			h('div', {}, h('h1', {}, 'Clean up'), h('small', {}, 'Nothing moves until you click, and you can undo it.')),
			h('a.button.quiet', { href: window.OC.generateUrl('/apps/files/trashbin') }, 'Open trash')), h('div.bar', {}, tabs), folders(counts.folders), body),
		title: 'Clean up',
	}
}
