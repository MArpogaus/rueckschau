const version = new URL(import.meta.url).search
const { button, count, get, guard, h, image, post, range, say } = await import(`./ui.mjs${version}`)

const NOUNS = { people: 'People', place: 'Place' }

const text = (one) => {
	const photos = count(one.count, 'photo')
	return one.by === 'trip' ? `${range(one.start, one.end)} · ${photos}` : [NOUNS[one.by], photos].filter(Boolean).join(' · ')
}

const card = (one) => h('a.card', { href: `#/collection/${one.id}` },
	one.cover ? image(one.cover) : h('span.blank'),
	one.new > 0 && h('span.new', {}, `${one.new} new`),
	h('h3', {}, one.title),
	h('small', {}, text(one)),
	one.album && h('small', {}, `Album “${one.album}”`),
)

const group = (title, list) => list.length > 0 && [h('h2', {}, title), h('div.cards', {}, list.map(card))]

const empty = () => document.querySelector('#rueckschau').dataset.on
	? 'Your first collections come tonight. With many photos it can take several nights.'
	: 'Rückschau is off. Turn it on in the settings to get your best photos each night.'

let copies = null

const clean = () => {
	const node = h('a.clean', { href: '#/cleanup' }, h('div', {}, h('h3', {}, 'Clean up'), h('small', {}, 'Copies and flawed shots. The best file always stays.')), h('span.button', {}, 'Open'))
	copies.then((found) => {
		node.querySelector('h3').textContent = found.copies ? `${count(found.copies, 'duplicate')} to clean up` : 'No duplicates left'
	}).catch(() => {})
	return node
}

let known = null

/** Load the collections again before the next start page shows. */
export const forget = () => { known = null }

const draw = (all, only) => {
	const hidden = all.filter((one) => one.hidden)
	const list = only === 'hidden' ? hidden : all.filter((one) => !one.hidden)
	const people = list.filter((one) => one.by === 'people')
	const years = Map.groupBy(list.filter((one) => one.by !== 'people'), (one) => one.year)
	const node = h('div')
	const settings = window.OC.generateUrl('/settings/user/rueckschau')
	const seen = button('.quiet', 'check', 'Mark all as seen', guard(async () => {
		await post('seen/all', {})
		known = null
		node.querySelectorAll('.new').forEach((mark) => mark.remove())
		seen.remove()
		say('All picks are marked as seen.')
	}))
	node.append(
		h('header.top', {}, h('h1', {}, only === 'hidden' ? 'Hidden collections' : 'Rückschau'),
			list.some((one) => one.new > 0) && seen,
			only === 'hidden' ? h('a.button.quiet', { href: '#/' }, 'All collections') : h('a.button.quiet', { href: settings }, 'Settings')),
		...[only !== 'hidden' && all.length > 0 && clean(),
			list.length === 0 && h('p.empty', {}, all.length ? 'Nothing here.' : empty()),
			...[...years].map(([year, some]) => group(String(year), some)),
			group('People', people),
			only !== 'hidden' && hidden.length > 0 && h('p.more', {}, h('a.button.quiet', { href: '#/hidden' }, `Hidden collections ${hidden.length}`)),
		].flat(2).filter(Boolean),
	)
	return node
}

/**
 * The start page. It shows the collections of the last visit at once and
 * replaces them when the answer of the server differs.
 */
export const home = async (only) => {
	copies = get('cleanup')
	const load = async () => { known = await get('collections') }
	const old = known
	if (old === null) {
		await load()
	}
	const page = h('div', {}, draw(known, only))
	if (old !== null) {
		load().then(() => JSON.stringify(old) !== JSON.stringify(known) && page.replaceChildren(draw(known, only))).catch((error) => say(error.message))
	}
	return { node: page, title: 'Rückschau' }
}
