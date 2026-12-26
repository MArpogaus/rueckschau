const place = () => document.querySelector('#scenes')

const post = async (url, body) => {
	const answer = await fetch(url, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json', requesttoken: window.OC.requestToken },
		body: JSON.stringify(body),
	})
	if (!answer.ok) {
		throw new Error(answer.status)
	}
	return answer.json()
}

const attempt = (url, body) => post(url, body).catch(() => ({ error: 'Nextcloud did not answer. Reload the page to see what is done.' }))

const say = (text) => { document.querySelector('[data-said]').textContent = text }

const line = (text, error, ...buttons) => {
	const node = Object.assign(document.createElement('div'), { className: error ? 'notice error' : 'notice' })
	node.append(Object.assign(document.createElement('span'), { textContent: text }), ...buttons)
	return node
}

const label = (scene) => {
	const button = scene.querySelector('[data-trash]')
	const number = scene.querySelectorAll('input:checked').length
	button.hidden = number === 0
	button.textContent = `Trash ${number} weak ${number === 1 ? 'shot' : 'shots'}`
}

let queue = Promise.resolve()

const undo = (scene, receipt, { trashed, kept }) => {
	const button = Object.assign(document.createElement('button'), { type: 'button', className: 'quiet', textContent: 'Undo' })
	button.setAttribute('aria-label', `Undo, scene of ${scene.querySelector('h2').textContent}`)
	button.addEventListener('click', () => {
		button.disabled = true
		queue = queue.then(async () => {
			const { error, text, lost } = await attempt(place().dataset.undo, { trashed, kept })
			say(error ?? text)
			if (error) {
				receipt.querySelector('span').textContent = error
				button.disabled = false
				return
			}
			if (lost > 0) {
				receipt.replaceWith(line(text, true))
				return
			}
			receipt.replaceWith(scene)
			scene.querySelector('h2').focus({ preventScroll: true })
		})
	})
	receipt.append(button)
}

const act = (scene, action) => {
	const ids = (selector) => [...scene.querySelectorAll(`input:enabled${selector}`)].map((box) => Number(box.value))
	const body = {
		time: Number(place().dataset.time),
		keeper: Number(scene.dataset.keeper),
		trash: action === 'trash' ? ids(':checked') : [],
		keep: action === 'trash' ? ids(':not(:checked)') : ids(''),
	}
	scene.failure?.remove()
	scene.inert = true
	const rest = [...place().querySelectorAll('.scene')]
	const next = rest.slice(rest.indexOf(scene) + 1).find((other) => !other.inert)
	const target = next?.querySelector('h2') ?? document.querySelector('.next a') ?? document.querySelector('.top a')
	target.focus({ preventScroll: true })
	queue = queue.then(async () => {
		const done = await attempt(scene.getAttribute('action'), body)
		scene.inert = false
		say(done.error ?? done.text)
		if (done.error) {
			scene.failure = line(done.error, true)
			scene.before(scene.failure)
			return
		}
		const receipt = line(done.text, done.deleted > 0)
		scene.replaceWith(receipt)
		done.trashed.length + done.kept.length > 0 && undo(scene, receipt, done)
	})
}

const narrow = async (form) => {
	const { error } = await attempt(form.getAttribute('action'), { folders: form.elements.folders.value })
	if (!error) {
		window.location = window.location.pathname
		return
	}
	const alert = form.querySelector('[role=alert]')
	alert.textContent = error
	alert.hidden = false
}

const browse = (form) => window.OC.dialogs.filepicker('Choose a folder', (path) => {
	const lines = form.elements.folders.value.split('\n').filter((text) => text.trim() !== '')
	form.elements.folders.value = [...lines, path || '/'].join('\n')
	form.closest('details').open = true
}, false, 'httpd/unix-directory', true, undefined, '/', { allowDirectoryChooser: true })

document.addEventListener('keydown', (event) => {
	if (event.key === 'Enter' && event.target.matches('.scene input')) {
		event.preventDefault()
	}
})

document.addEventListener('change', (event) => {
	const scene = event.target.closest('.scene')
	scene && label(scene)
})

document.addEventListener('submit', (event) => {
	if (event.target.matches('.scene')) {
		event.preventDefault()
		act(event.target, event.submitter?.value ?? 'keep')
	} else if (event.target.matches('[data-narrow]')) {
		event.preventDefault()
		narrow(event.target)
	}
})

document.addEventListener('click', (event) => {
	const button = event.target.closest('[data-browse]')
	button && browse(button.form)
})
