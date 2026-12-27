const PATHS = {
	back: 'M20 11H7.8l5.6-5.6L12 4l-8 8 8 8 1.4-1.4L7.8 13H20z',
	right: 'M4 11h12.2l-5.6-5.6L12 4l8 8-8 8-1.4-1.4 5.6-5.6H4z',
	check: 'M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z',
	close: 'M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12z',
	dots: 'M12 8a2 2 0 100-4 2 2 0 000 4zm0 2a2 2 0 100 4 2 2 0 000-4zm0 6a2 2 0 100 4 2 2 0 000-4z',
	flag: 'M14.4 6 14 4H5v17h2v-7h5.6l.4 2h7V6z',
	heart: 'M12 21.3l-1.4-1.3C5.4 15.4 2 12.3 2 8.5 2 5.4 4.4 3 7.5 3c1.700 0 3.400.8 4.500 2.100C13.100 3.800 14.800 3 16.500 3 19.600 3 22 5.400 22 8.500c0 3.800-3.400 6.900-8.600 11.500z',
	lock: 'M18 8h-1V6A5 5 0 007 6v2H6a2 2 0 00-2 2v10c0 1.100.9 2 2 2h12a2 2 0 002-2V10a2 2 0 00-2-2zM9 6a3 3 0 016 0v2H9z',
	question: 'M11 18h2v-2h-2zm1-16a10 10 0 100 20 10 10 0 000-20zm0 18a8 8 0 110-16 8 8 0 010 16zm0-14a4 4 0 00-4 4h2a2 2 0 114 0c0 2-3 1.800-3 5h2c0-2.300 3-2.500 3-5a4 4 0 00-4-4z',
	spark: 'M12 2l2.200 7.800L22 12l-7.800 2.200L12 22l-2.200-7.800L2 12l7.800-2.200z',
	stack: 'M4 6H2v14c0 1.100.9 2 2 2h14v-2H4zm16-4H8c-1.100 0-2 .9-2 2v12c0 1.100.9 2 2 2h12c1.100 0 2-.9 2-2V4c0-1.100-.9-2-2-2z',
	star: 'M12 17.300 18.200 21l-1.600-7L22 9.200l-7.200-.6L12 2 9.200 8.600 2 9.200 7.500 14l-1.700 7z',
	starOutline: 'M22 9.240l-7.190-.62L12 2 9.190 8.630 2 9.240l5.460 4.730L5.820 21 12 17.270 18.180 21l-1.630-7.030zM12 15.400l-3.760 2.270 1-4.280-3.320-2.880 4.380-.38L12 6.100l1.710 4.040 4.380.38-3.320 2.880 1 4.280z',
	trash: 'M6 19c0 1.100.9 2 2 2h8c1.100 0 2-.9 2-2V7H6zM19 4h-3.500l-1-1h-5l-1 1H5v2h14z',
	undo: 'M12.500 8c-2.650 0-5.050.99-6.900 2.600L2 7v9h9l-3.620-3.620c1.390-1.160 3.160-1.880 5.120-1.880 3.540 0 6.550 2.310 7.600 5.500l2.370-.78C21.080 11.030 17.150 8 12.500 8z',
	zoom: 'M15.500 14h-.8l-.3-.3a6.500 6.500 0 10-.7.7l.3.3v.8l5 5 1.500-1.500zm-6 0a4.500 4.500 0 110-9 4.500 4.500 0 010 9z',
}

const append = (node, children) => {
	node.append(...children.flat(Infinity).filter((child) => child !== null && child !== undefined && child !== false))
	return node
}

export const icon = (name) => {
	const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
	svg.setAttribute('viewBox', '0 0 24 24')
	svg.setAttribute('aria-hidden', 'true')
	svg.setAttribute('class', 'icon')
	const path = document.createElementNS(svg.namespaceURI, 'path')
	path.setAttribute('d', PATHS[name])
	svg.append(path)
	return svg
}

/**
 * Make an element. Texts never become markup.
 *
 * @param {string} tag name with classes, for example button.quiet
 * @param {object} options attributes; a function is an event listener, false and null leave it out
 * @param {...(Node|string|Array|null|false)} children content
 */
export const h = (tag, options = {}, ...children) => {
	const [name, ...classes] = tag.split('.')
	const node = document.createElement(name)
	node.classList.add(...classes)
	for (const [key, value] of Object.entries(options)) {
		if (typeof value === 'function') {
			node.addEventListener(key, value)
		} else if (key === 'class') {
			node.classList.add(...value.split(' ').filter(Boolean))
		} else if (key === 'checked' || key === 'disabled' || key === 'hidden') {
			node[key] = value
		} else if (value !== null && value !== undefined && value !== false) {
			node.setAttribute(key, value === true ? '' : value)
		}
	}
	return append(node, children)
}

export const button = (tag, symbol, text, click, options = {}) => {
	const node = h(`button${tag}`, { type: 'button', click, ...options })
	symbol && node.append(icon(symbol))
	return append(node, [text])
}

export const iconButton = (tag, symbol, label, click, options = {}) => button(tag, symbol, null, click, { 'aria-label': label, title: label, ...options })

export const count = (number, noun) => `${number.toLocaleString('en')} ${noun}${number === 1 ? '' : 's'}`

const date = (text) => new Date(`${text.replace(' ', 'T')}${text.length === 10 ? 'T00:00' : ''}`)
const format = (text, options) => date(text).toLocaleDateString('en-GB', options)

export const day = (text) => format(text, { day: 'numeric', month: 'long', year: 'numeric' })

export const time = (photo) => {
	if (!photo.taken) {
		return photo.day ? day(photo.day) : 'No date'
	}
	return `${day(photo.day)}, ${photo.taken.slice(11, 16)}`
}

export const range = (start, end) => {
	if (start === end) {
		return day(end)
	}
	const year = start.slice(0, 4) === end.slice(0, 4)
	const month = year && start.slice(0, 7) === end.slice(0, 7)
	return `${format(start, { day: 'numeric', ...(month ? {} : { month: 'long' }), ...(year ? {} : { year: 'numeric' }) })} to ${day(end)}`
}

export const thumb = (id, size = 512) => window.OC.generateUrl(`/core/preview?fileId=${id}&x=${size}&y=${size}&a=1`)

const waiting = new Set()
let timer = null

const next = () => {
	const [image] = waiting
	if (!image) {
		clearInterval(timer)
		timer = null
		return
	}
	waiting.delete(image)
	near.unobserve(image)
	image.src = image.dataset.src
}

const near = new IntersectionObserver((entries) => {
	entries.forEach(({ isIntersecting, target }) => isIntersecting ? waiting.add(target) : waiting.delete(target))
	timer ??= setInterval(next, 20)
}, { root: document.querySelector('#app-content'), rootMargin: '600px' })

/**
 * A preview that loads near the visible part of the page. Only 50 previews
 * start per second, because a proxy can block a browser that asks for more.
 */
export const image = (id, alt = '', size = 512) => {
	const node = h('img', { 'data-src': thumb(id, size), alt })
	near.observe(node)
	return node
}

let hide

/**
 * Show a short message, with a button that takes the last action back.
 *
 * @param {string} text the message
 * @param {Function|null} undo what the button does
 */
export const say = (text, undo = null) => {
	const place = document.querySelector('#rueckschau-toast')
	clearTimeout(hide)
	const close = () => place.replaceChildren()
	place.replaceChildren(h('div.toast', {},
		h('span', {}, text),
		undo && button('', null, 'Undo', () => { close(); Promise.resolve(undo()).catch((error) => say(error.message)) }),
		iconButton('.quiet', 'close', 'Close', close),
	))
	hide = setTimeout(close, undo ? 12000 : 6000)
}

/**
 * Do the work of a button once: it is off until the work ends, and a failure
 * shows as a message.
 */
export const guard = (work) => async (event) => {
	const node = event.currentTarget
	node.disabled = true
	try {
		await work()
	} catch (error) {
		say(error.message)
	} finally {
		node.disabled = false
	}
}

const call = async (method, path, body) => {
	const answer = await fetch(window.OC.generateUrl(`/apps/rueckschau/api/${path}`), {
		method,
		headers: { requesttoken: window.OC.requestToken, ...(body ? { 'Content-Type': 'application/json' } : {}) },
		body: body && JSON.stringify(body),
	})
	const content = await answer.json().catch(() => null)
	if (!answer.ok || content?.error) {
		throw new Error(content?.error ?? 'Nextcloud did not answer. Try again.')
	}
	return content
}

export const get = (path) => call('GET', path)
export const post = (path, body) => call('POST', path, body)
