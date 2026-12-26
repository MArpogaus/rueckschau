const version = new URL(import.meta.url).search
const { button, count, h, icon, iconButton, image, thumb, time } = await import(`./ui.mjs${version}`)

const GRADES = { sharpness: 'Sharp', exposure: 'Light', eyes: 'Eyes open', smile: 'Smiling', taste: 'Your taste' }
export const FLAWS = { blurry: 'Blurry', light: 'Bad light', eyes: 'Closed eyes or looks away' }

let zoomed = false
let grades = false

const label = (state, photo, best) => {
	if (photo.rejected) {
		return ['bad', 'close', 'Rejected']
	}
	if (photo.mine) {
		return ['own', 'flag', 'My pick']
	}
	if (state.suggested(photo.fileid)) {
		return ['good', 'spark', 'Suggested']
	}
	if (photo.duplicate !== null && state.photo(photo.duplicate)) {
		return ['less', 'stack', 'Nearly the same']
	}
	if (photo.flaws.length) {
		return ['bad', 'close', FLAWS[photo.flaws[0]]]
	}
	return photo.smile < best.smile ? ['less', 'close', 'Fewer smiles'] : ['good', 'check', 'About as good']
}

const reasons = (state, photo) => {
	const people = photo.eyes !== null && photo.eyes !== undefined
	const list = [
		photo.flaws.includes('blurry') ? ['bad', 'close', 'Blurry'] : ['good', 'check', 'Sharp enough'],
		photo.flaws.includes('light') && ['bad', 'close', 'Too dark or too bright'],
		people && (photo.eyes === 100 ? ['good', 'check', 'All eyes open, all faces to the camera'] : ['bad', 'close', 'Someone has closed eyes or looks away']),
		people && (photo.smile === 100 ? ['good', 'check', 'Everyone smiles'] : ['less', 'question', photo.smile ? 'Not everyone smiles' : 'No smile']),
		photo.liked && ['good', 'star', 'Your favorite'],
	]
	const scene = state.shots(photo.fileid).filter((shot) => shot.scene !== null && shot.scene === photo.scene && !shot.rejected)
	if (state.data.taste && state.suggested(photo.fileid) && !photo.liked && scene.some((shot) => shot.shot > photo.shot)) {
		list.push(['good', 'heart', 'Closest to your taste'])
	}
	return list.filter(Boolean)
}

const line = ([kind, symbol, text]) => h('li', {}, h(`span.${kind}`, {}, icon(symbol)), text)

const table = (reference, photo) => h('table.grades', {}, h('thead', {}, h('tr', {}, h('td'), reference && h('th', { scope: 'col' }, 'Pick'), h('th', { scope: 'col' }, 'This shot'))),
	h('tbody', {}, Object.entries(GRADES).filter(([grade]) => photo[grade] !== null).map(([grade, name]) => h('tr', {}, h('th', { scope: 'row' }, name),
		[reference, photo].filter(Boolean).map((shot) => h('td', {}, shot[grade] === null ? '' : h('meter', { min: 0, max: 100, value: shot[grade], title: Math.round(shot[grade]) }, String(Math.round(shot[grade])))))))))

/**
 * The shots of one motif side by side: the pick, the shown shot and all others.
 */
export const compare = (state, actions, close, draw) => {
	const shots = state.shots(state.open.at)
	const motif = state.motifOf.get(state.open.at)
	const photo = state.photo(state.open.current)
	const pick = state.photo(motif?.shown[0] ?? photo.fileid)
	const both = pick !== photo
	const node = h('section', { 'aria-label': `Compare the shots from ${time(photo)}` })

	const move = (event) => {
		const box = event.currentTarget.getBoundingClientRect()
		node.style.setProperty('--x', `${100 * (event.clientX - box.left) / box.width}%`)
		node.style.setProperty('--y', `${100 * (event.clientY - box.top) / box.height}%`)
	}
	const figure = (shot, name) => {
		const [kind, symbol, text] = label(state, shot, pick)
		return h('figure', {}, h('div.frame', { class: zoomed ? 'zoomed' : '', pointermove: move, click: (event) => { zoomed = !zoomed; move(event); draw() } }, h('img', { src: thumb(shot.fileid, zoomed ? 2048 : 1024), alt: `${name} from ${time(shot)}` })),
			h('figcaption', {}, h(`span.tag.${{ good: 'fresh', less: 'plain' }[kind] ?? kind}`, {}, icon(symbol), text), h('span.space'),
				shot === photo && motif && [
					button('', shot.rejected ? 'undo' : 'close', shot.rejected ? 'Take back' : 'Reject', () => actions.reject(shot)),
					button(shot.mine ? '' : '.own', 'flag', shot.mine ? 'Not my pick' : 'My pick', () => actions.mine(shot), { 'aria-pressed': String(shot.mine) }),
				]))
	}
	const title = state.suggested(photo.fileid) ? 'Why this one is suggested' : photo.rejected ? 'You rejected this shot' : photo.flaws.length ? 'Why it is not suggested' : 'About this shot'
	node.append(
		h('header', {}, h('h3', {}, time(shots[0])), h('small', {}, count(shots.length, 'shot')), h('span.space'),
			button('.quiet', 'zoom', zoomed ? 'Whole photo' : 'Zoom', () => { zoomed = !zoomed; draw() }, { 'aria-pressed': String(zoomed) }),
			iconButton('.quiet', 'close', 'Close the comparison', close)),
		h('div.duo', { class: both ? '' : 'one' }, both && figure(pick, 'Pick'), figure(photo, 'Shown shot'),
			h('div.why', {}, h('h3', {}, title), h('ul', {}, reasons(state, photo).map(line)),
				h('details', { open: grades, toggle: (event) => { grades = event.target.open } }, h('summary', {}, 'Show the grades'), table(both ? pick : null, photo)),
				motif?.shots.some((id) => state.photo(id).mine) && button('.quiet', 'spark', 'Back to the suggestion', () => actions.suggestion(motif)))),
		h('ul.strip', {}, shots.map((shot) => {
			const [kind, symbol, text] = label(state, shot, pick)
			return h('li', { class: shot === photo ? 'current' : '' },
				h('button', { type: 'button', 'aria-pressed': String(shot === photo), 'aria-label': `Show the shot from ${time(shot)}: ${text}`, click: () => { state.open.current = shot.fileid; draw() } }, image(shot.fileid, '', 256)),
				h(`small.${kind}`, {}, icon(symbol), text))
		})),
	)
	return node
}
