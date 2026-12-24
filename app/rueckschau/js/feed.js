const boxes = () => [...document.querySelectorAll('#rueckschau-photos input[name="ids[]"]')]

const dav = (path) => window.OC.linkToRemote('dav') + '/files/' + window.OC.getCurrentUser().uid + window.OC.encodePath(path)

const fileInfo = ({ dataset, innerText }, position) => ({
	fileid: Number(dataset.fileid),
	filename: dataset.path,
	source: dav(dataset.path) + '#' + position,
	basename: [innerText.trim(), dataset.path.split('/').pop()].filter(Boolean).join(': '),
	mime: dataset.mime,
	etag: dataset.etag,
	hasPreview: true,
	permissions: 'G',
})

document.addEventListener('DOMContentLoaded', () => {
	document.querySelectorAll('#rueckschau-photos .all').forEach((label) => { label.hidden = false })
})

document.addEventListener('change', (event) => {
	if (event.target.matches('#rueckschau-photos [data-all]')) {
		boxes().forEach((box) => { box.checked = event.target.checked })
	} else if (event.target.matches('#rueckschau-photos input[name="ids[]"]')) {
		document.querySelector('#rueckschau-photos [data-all]').checked = boxes().every((box) => box.checked)
	}
})

document.addEventListener('click', (event) => {
	const link = event.target.closest('#rueckschau-photos a[data-path]')
	if (!link || !window.OCA?.Viewer || event.ctrlKey || event.metaKey || event.shiftKey) {
		return
	}
	event.preventDefault()
	const links = [...document.querySelectorAll('#rueckschau-photos a[data-path]')]
	const start = links.indexOf(link)
	const list = [...links.slice(start), ...links.slice(0, start)].map(fileInfo)
	window.OCA.Viewer.open({ fileInfo: list[0], list, enableSidebar: false })
})
