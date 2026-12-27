const version = new URL(import.meta.url).search
const { button, h } = await import(`./ui.mjs${version}`)
const { home } = await import(`./home.mjs${version}`)
const { collection } = await import(`./collection.mjs${version}`)
const { cleanup } = await import(`./cleanup.mjs${version}`)

const PAGES = { collection, cleanup }
const root = document.querySelector('#rueckschau')
let leave = null
let turn = 0
let left = ''
const places = {}

const show = async () => {
	const mine = ++turn
	places[left] = root.parentElement.scrollTop
	left = window.location.hash
	root.replaceChildren(h('p.empty', { role: 'status' }, 'Loading …'))
	const close = leave
	leave = null
	await close?.()
	const [page, id] = decodeURIComponent(window.location.hash.slice(2)).split(/\/(.*)/s)
	const open = PAGES[page] ?? (() => home(page))
	if (mine !== turn) {
		return
	}
	try {
		const { node, close, title } = await open(id)
		if (mine === turn) {
			root.replaceChildren(node)
			root.parentElement.scrollTop = page in PAGES ? 0 : places[left] ?? 0
			const heading = node.querySelector('h1')
			heading.tabIndex = -1
			heading.focus({ preventScroll: true })
			document.title = `${title} - Nextcloud`
			leave = close
		}
	} catch (error) {
		if (mine === turn) {
			root.replaceChildren(h('div.empty', { role: 'alert' }, h('p', {}, error.message), page ? h('a.button', { href: '#/' }, 'Back to Rückschau') : button('', null, 'Try again', show)))
		}
	}
}

window.addEventListener('hashchange', show)
show()
