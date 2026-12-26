const version = new URL(import.meta.url).search
const { button, h, icon, iconButton, thumb, time } = await import(`./ui.mjs${version}`)

/**
 * Show photos in full screen. PhotoSwipe is the viewer of the Memories app.
 *
 * @param {object} state the collection
 * @param {number[]} ids the photos in their order
 * @param {number} start the first photo
 * @param {object} actions what the user can do with a photo
 * @param {Function} closed gets the last photo
 */
export const view = async (state, ids, start, actions, closed) => {
	const { default: PhotoSwipe } = await import(`./vendor/photoswipe.esm.min.js${version}`)
	const slide = (id) => {
		const photo = state.photo(id)
		return { id, src: thumb(id, 2048), msrc: thumb(id), width: photo.width || 1600, height: photo.height || 1200, alt: `Photo from ${time(photo)}` }
	}
	const slides = ids.map(slide)
	const toast = document.querySelector('#rueckschau-toast')
	const home = toast.parentElement
	const pswp = new PhotoSwipe({ dataSource: slides, index: ids.indexOf(start), close: false, zoom: false, counter: false, arrowPrev: true, arrowNext: true, bgOpacity: 1, wheelToZoom: true, loop: false, showHideAnimationType: 'fade', clickToCloseNonZoomable: false, tapAction: 'toggle-controls', imageClickAction: 'toggle-controls', bgClickAction: 'toggle-controls' })
	const top = h('div.viewer-top')
	const caption = h('div.viewer-caption')
	const bottom = h('div.viewer-bottom')
	const current = () => state.photo(slides[pswp.currIndex].id)

	const run = (work, next = false) => async () => {
		const photo = current()
		await work(photo)
		if (next && photo.rejected) {
			const instead = state.motifOf.get(photo.fileid)?.shown.find((id) => !slides.some((one) => one.id === id))
			if (instead && state.tab !== 'all') {
				slides.splice(pswp.currIndex + 1, 0, slide(instead))
				pswp.refreshSlideContent(pswp.currIndex + 1)
			}
			pswp.next()
		}
		draw()
	}

	const draw = () => {
		const photo = current()
		const shots = state.shots(photo.fileid).length
		const unsure = state.unsure.has(photo.fileid)
		const tools = [
			['close', photo.rejected ? 'Take back' : 'Reject', photo.rejected ? 'bad' : '', run(actions.reject, true), photo.rejected],
			shots > 1 && ['flag', photo.mine ? 'Not my pick' : 'My pick', photo.mine ? 'own' : '', run(actions.mine), photo.mine],
			shots > 1 && ['stack', `Compare ${shots} shots`, '', () => { pswp.close(); actions.compare(photo) }],
			unsure && !photo.rejected && ['check', `Belongs to this ${actions.noun}`, '', run(() => actions.belongs([photo.fileid], true))],
			state.added.has(photo.fileid) && ['undo', `Remove from this ${actions.noun}`, '', run(() => actions.belongs([photo.fileid], false))],
		].filter(Boolean)
		const pressed = (on) => on === undefined ? {} : { 'aria-pressed': String(on) }
		const focus = document.activeElement?.getAttribute('data-tool')
		const [kind, symbol, text] = photo.rejected ? ['bad', 'close', 'Rejected'] : photo.mine ? ['own', 'flag', 'My pick']
			: unsure ? ['unsure', 'question', 'Date uncertain'] : state.suggested(photo.fileid) ? ['fresh', 'spark', 'Suggested'] : []
		const place = `${pswp.currIndex + 1} of ${slides.length}`
		top.replaceChildren(
			iconButton('', 'back', 'Close full screen', () => pswp.close(), { 'data-tool': 'back' }),
			h('div.when', {}, time(photo), h('small', {}, place)),
			iconButton(photo.liked ? '.liked' : '', photo.liked ? 'star' : 'starOutline', photo.liked ? 'Remove from favorites' : 'Favorite', run(actions.like), { 'data-tool': 'star', 'aria-pressed': String(photo.liked) }),
			...tools.map(([name, title, state, click, on]) => iconButton('.wide', name, title, click, { class: state, 'data-tool': name, ...pressed(on) })),
			h('a.button', { href: window.OC.generateUrl(`/f/${photo.fileid}`), target: '_blank', rel: 'noopener', title: 'Show in Files', 'aria-label': 'Show in Files' }, icon('folder')),
		)
		bottom.replaceChildren(...tools.map(([name, title, state, click, on]) => button('', name, title.replace(/ to this .*| from this .*| \d+ shots/, ''), click, { class: state, 'aria-label': title, ...pressed(on) })))
		caption.replaceChildren(...[
			kind && h(`span.tag.${kind}`, {}, icon(symbol), text),
			h('span.when', {}, time(photo), h('small', {}, ` · ${place}`)),
			unsure && h('small', {}, actions.why(photo)),
		].filter(Boolean))
		top.querySelector(`[data-tool="${focus}"]`)?.focus()
	}

	pswp.on('uiRegister', () => {
		for (const [name, element] of Object.entries({ top, caption, bottom })) {
			pswp.ui.registerElement({ name: `rueckschau-${name}`, className: 'viewer-part', appendTo: 'root', order: 1, onInit: (part) => part.append(element) })
		}
	})
	pswp.on('afterInit', () => { pswp.element.append(toast); draw() })
	pswp.on('change', draw)
	pswp.on('keydown', ({ originalEvent: event }) => {
		const work = event.ctrlKey || event.metaKey || event.altKey ? null : { f: run(actions.like), x: run(actions.reject, true) }[event.key]
		if (work) {
			event.preventDefault()
			work()
		}
	})
	let last = start
	pswp.on('change', () => { last = slides[pswp.currIndex].id })
	pswp.on('destroy', () => { home.append(toast); closed(last) })
	pswp.init()
}
