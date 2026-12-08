// Uploads a file straight from the browser to S3 or R2, for kevinkaske/pooch_s3.
// Add data-upload-prepare and data-upload-confirm to a file input (see views/files/index.php).
// The layout needs <?php echo csrfMetaTag(); ?> in its <head>.
//
// 1. POST the file's type and size to the prepare URL. The app answers with a one-time link.
// 2. PUT the file to that link, with the headers the app sent. Storage refuses any other
//    size or type, and refuses the link once the file is stored.
// 3. POST the token back to the confirm URL, which records the file.
(function () {
	function csrfToken() {
		var meta = document.querySelector('meta[name="csrf-token"]');
		return meta ? meta.getAttribute('content') : '';
	}

	function post(url, fields) {
		var body = new URLSearchParams(fields);
		return fetch(url, {
			method: 'POST',
			headers: { 'X-CSRF-Token': csrfToken(), 'Accept': 'application/json' },
			body: body,
			credentials: 'same-origin'
		}).then(function (response) {
			return response.json().catch(function () { return {}; }).then(function (data) {
				if (!response.ok) {
					throw new Error(data.error || 'Something went wrong. Please try again.');
				}
				return data;
			});
		});
	}

	function upload(input) {
		var file = input.files[0];
		var status = document.querySelector('[data-upload-status]');
		var say = function (text) { if (status) { status.textContent = text; } };
		if (!file) {
			return;
		}
		input.disabled = true;
		say('Uploading ' + file.name + '…');

		post(input.dataset.uploadPrepare, { type: file.type, size: file.size })
			.then(function (upload) {
				return fetch(upload.url, { method: upload.method, headers: upload.headers, body: file })
					.then(function (response) {
						if (!response.ok) {
							throw new Error('The upload was refused. Please try again.');
						}
						return post(input.dataset.uploadConfirm, { token: upload.token, filename: file.name });
					});
			})
			.then(function () {
				say('Uploaded ' + file.name + '.');
				window.location.reload();
			})
			.catch(function (error) {
				say(error.message);
				input.disabled = false;
				input.value = '';
			});
	}

	document.addEventListener('change', function (event) {
		if (event.target.matches('input[type="file"][data-upload-prepare]')) {
			upload(event.target);
		}
	});
})();
