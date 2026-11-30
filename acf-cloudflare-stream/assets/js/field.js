/**
 * Included when cloudflare_stream fields are rendered for editing by publishers.
 */
(function ($) {
	function sanitizeHTML(str) {
		return str.replace(/[&<>"']/g, match => ({
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#39;'
		})[match]);
	}

	function validateFile(file, error_area) {
		const allowedTypes = ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime', 'video/mpeg', 'video/x-msvideo'];
		if (!allowedTypes.includes(file.type)) {
			error_area.html('Please upload a valid video file (MP4, WebM, or OGG).').show();
			return false;
		}

		const maxSize = 1024 * 1024 * 500; // 500MB
		if (file.size > maxSize) {
			error_area.html('File size must be less than 500MB').show();
			return false;
		}
		return true;
	}

	/**
	 * Extract a human-readable error from a Cloudflare API response object.
	 */
	function cfErrorMessage(data) {
		if (data && data.errors && data.errors.length) {
			return data.errors[0].message || JSON.stringify(data.errors[0]);
		}
		return 'Unknown error';
	}

	// Cloudflare Stream video UIDs are 32 hex characters; pull one out of a stored manifest URL
	// since the field only persists the HLS/DASH URLs, not the raw video_id.
	function extractVideoId(url) {
		const match = (url || '').match(/[0-9a-f]{32}/i);
		return match ? match[0] : null;
	}

	function cfAjax(action, data) {
		// Wrap in Promise.resolve() so every caller gets a real native Promise rather than
		// jQuery's own Deferred/jqXHR implementation, which supports .then()/.catch() but
		// never implemented .finally() — several call sites below rely on .finally().
		return Promise.resolve($.ajax({
			type: "POST",
			url: ajaxurl,
			data: Object.assign({ action: action, nonce: nsz_cloudflare_stream.nonce }, data || {}),
			timeout: 30000,
		}));
	}

	/**
	 * Uploads a file via a plain XHR POST to a pre-authorized Cloudflare URL (no auth
	 * headers needed — the URL is already credentialed). Returns both the xhr (so the
	 * caller can store it for abort-on-reselect) and a promise that settles on completion.
	 */
	function uploadFileXhr(url, file, onProgress) {
		const xhr = new XMLHttpRequest();
		const formData = new FormData();
		formData.append('file', file);

		const promise = new Promise(function (resolve, reject) {
			xhr.open('POST', url);

			xhr.upload.addEventListener('progress', function (e) {
				if (e.lengthComputable && onProgress) {
					onProgress(((e.loaded / e.total) * 100).toFixed(2));
				}
			});

			xhr.addEventListener('load', function () {
				if (xhr.status < 200 || xhr.status >= 400) {
					reject(new Error('Upload failed (HTTP ' + xhr.status + '): ' + xhr.responseText));
					return;
				}
				resolve();
			});

			xhr.addEventListener('error', function () {
				reject(new Error('Upload failed. Please check your connection and try again.'));
			});

			xhr.send(formData);
		});

		return { xhr: xhr, promise: promise };
	}

	/**
	 * Repeatedly calls check() every intervalMs until it reports completion or maxAttempts
	 * is reached, isolating the "poll on a timer" plumbing from what's actually being
	 * checked. check() receives the attempt number and must return a Promise resolving to
	 * either { done: true, value } once finished, or { done: false, timeoutMessage } to
	 * keep polling.
	 */
	function pollUntil(check, maxAttempts, intervalMs) {
		function attempt(n) {
			return check(n).then(function (result) {
				if (result.done) {
					return result.value;
				}
				if (n >= maxAttempts) {
					throw new Error(result.timeoutMessage || 'Timed out waiting for Cloudflare.');
				}
				return new Promise(function (resolve) {
					setTimeout(resolve, intervalMs);
				}).then(function () {
					return attempt(n + 1);
				});
			});
		}
		return attempt(1);
	}

	// Cloudflare Stream must finish encoding ("readyToStream") before captions can be generated.
	// Poll on a short interval since there's no push notification available to the browser.
	function waitForVideoReady(videoId, onStatusUpdate) {
		return pollUntil(function () {
			return cfAjax('nsz_cfstream_get_video', { video_id: videoId }).then(function (data) {
				if (!data || !data.result) {
					throw new Error(cfErrorMessage(data));
				}
				if (data.result.readyToStream) {
					return { done: true, value: data.result };
				}
				if (onStatusUpdate) {
					onStatusUpdate(data.result.status && data.result.status.pctComplete);
				}
				return { done: false, timeoutMessage: 'Timed out waiting for Cloudflare to finish processing the video.' };
			});
		}, 30, 5000); // ~2.5 minutes at 5s intervals
	}

	// Polls the caption list (Cloudflare has no single-caption status endpoint) until the
	// requested language reaches a terminal status of "ready" or "error".
	function waitForCaptionReady(videoId, language) {
		return pollUntil(function () {
			return cfAjax('nsz_cfstream_list_captions', { video_id: videoId }).then(function (data) {
				if (!data || !data.success) {
					throw new Error(cfErrorMessage(data));
				}
				const caption = (data.result || []).find(function (c) { return c.language === language; });
				if (!caption) {
					throw new Error('Caption generation did not start.');
				}
				if (caption.status === 'ready' || caption.status === 'error') {
					return { done: true, value: caption };
				}
				return { done: false, timeoutMessage: 'Timed out waiting for caption generation to finish.' };
			});
		}, 24, 5000); // ~2 minutes at 5s intervals
	}

	/**
	 * Generates (or re-generates) Cloudflare Stream's AI auto-captions for a video and reflects
	 * progress/result in statusArea. Safe to call for a video that already has a caption in
	 * that language: a "ready"/"inprogress" caption is left alone, an "error" caption is deleted
	 * and regenerated (Cloudflare rejects generating over an existing language).
	 */
	function generateCaptionsForVideo(videoId, language, statusArea) {
		statusArea.removeClass('error ready').text('Checking video processing status...').show();

		return waitForVideoReady(videoId, function (pct) {
			statusArea.text('Cloudflare is still processing the video' + (pct ? ' (' + pct + '%)' : '') + '...');
		}).then(function () {
			return cfAjax('nsz_cfstream_list_captions', { video_id: videoId });
		}).then(function (data) {
			if (!data || !data.success) {
				throw new Error(cfErrorMessage(data));
			}

			const captions = data.result || [];
			const existing = captions.find(function (c) { return c.language === language; });

			if (existing && existing.status === 'ready') {
				return existing;
			}

			if (existing && existing.status === 'inprogress') {
				statusArea.text('Captions are already generating...');
				return waitForCaptionReady(videoId, language);
			}

			const removeExisting = existing
				? cfAjax('nsz_cfstream_delete_caption', { video_id: videoId, language: language })
				: $.Deferred().resolve().promise();

			return removeExisting.then(function () {
				statusArea.text('Generating captions...');
				return cfAjax('nsz_cfstream_generate_captions', { video_id: videoId, language: language });
			}).then(function (genData) {
				if (!genData || !genData.success) {
					throw new Error(cfErrorMessage(genData));
				}
				return waitForCaptionReady(videoId, language);
			});
		}).then(function (caption) {
			if (caption.status === 'error') {
				statusArea.addClass('error').text('Caption generation failed. Please try again.');
			} else {
				statusArea.addClass('ready').text('Captions ready: ' + caption.label + '.');
			}
			return caption;
		}).catch(function (error) {
			console.error('Caption generation error:', error);
			statusArea.addClass('error').text((error && error.message) || 'Error generating captions.').show();
		});
	}

	// Shows the current caption status for a field's configured language without starting
	// generation; used on field load and after picking a video from the browse modal.
	function refreshCaptionStatus(cfsWrap) {
		const statusArea = cfsWrap.find('.cloudflare-stream-captions-status');
		const language = cfsWrap.data('captionLanguage') || 'en';
		const videoId = extractVideoId(cfsWrap.find('.data-hls').val());

		if (!videoId) {
			statusArea.hide();
			return;
		}

		cfAjax('nsz_cfstream_list_captions', { video_id: videoId }).then(function (data) {
			if (!data || !data.success) {
				statusArea.hide();
				return;
			}

			const captions = data.result || [];
			const existing = captions.find(function (c) { return c.language === language; });

			if (!existing) {
				statusArea.removeClass('error ready').text('No captions generated yet.').show();
				return;
			}

			statusArea
				.toggleClass('ready', existing.status === 'ready')
				.toggleClass('error', existing.status === 'error')
				.text('Captions: ' + existing.label + ' (' + existing.status + ').')
				.show();
		}).catch(function () {
			statusArea.hide();
		});
	}

	/**
	 * Starts caption generation while managing the busy flag and button disabled state —
	 * shared by the manual "Generate Captions" button and the automatic post-upload
	 * trigger so neither can race the other on the same field. No-ops if already running.
	 */
	function runCaptionGeneration($field, $button, videoId, language, statusArea) {
		if ($field.data('isGeneratingCaptions')) {
			return;
		}

		$field.data('isGeneratingCaptions', true);
		$button.prop('disabled', true);

		generateCaptionsForVideo(videoId, language, statusArea).finally(function () {
			$field.data('isGeneratingCaptions', false);
			$button.prop('disabled', false);
		});
	}

	/**
	 * Handle autoplay/muted relationship
	 * When autoplay is checked, muted must be checked and disabled
	 */
	function handleAutoplayMutedRelationship($field) {
		const $autoplayCheckbox = $field.find('.data-autoplay');
		const $mutedCheckbox = $field.find('.data-muted');
		const $mutedHidden = $field.find('input[type="hidden"][name*="[muted]"]');

		function updateMutedState() {
			if ($autoplayCheckbox.is(':checked')) {
				$mutedCheckbox.prop('checked', true);
				$mutedCheckbox.prop('disabled', true);
				$mutedHidden.val('1');
			} else {
				$mutedCheckbox.prop('disabled', false);
			}
		}

		updateMutedState();

		$autoplayCheckbox.off('change.autoplay').on('change.autoplay', function() {
			updateMutedState();
		});

		$mutedCheckbox.off('change.muted').on('change.muted', function() {
			if ($autoplayCheckbox.is(':checked') && !$(this).is(':checked')) {
				$(this).prop('checked', true);
				$mutedHidden.val('1');
			} else {
				$mutedHidden.val($(this).is(':checked') ? '1' : '0');
			}
		});
	}

	/**
	 * Handle play_scrolled_into_view relationship with muted and loop
	 * When play_scrolled_into_view is checked, muted and loop must be checked and disabled
	 */
	function handlePlayScrolledIntoViewRelationship($field) {
		const $playScrolledCheckbox = $field.find('.data-play-scrolled-into-view');
		const $mutedCheckbox = $field.find('.data-muted');
		const $loopCheckbox = $field.find('.data-loop');
		const $mutedHidden = $field.find('input[type="hidden"][name*="[muted]"]');
		const $loopHidden = $field.find('input[type="hidden"][name*="[loop]"]');

		function updateDependentStates() {
			if ($playScrolledCheckbox.is(':checked')) {
				$mutedCheckbox.prop('checked', true);
				$loopCheckbox.prop('checked', true);
				$mutedCheckbox.prop('disabled', true);
				$loopCheckbox.prop('disabled', true);
				$mutedHidden.val('1');
				$loopHidden.val('1');
			} else {
				$mutedCheckbox.prop('disabled', false);
				$loopCheckbox.prop('disabled', false);
			}
		}

		updateDependentStates();

		$playScrolledCheckbox.off('change.playScrolled').on('change.playScrolled', function() {
			updateDependentStates();
		});

		$mutedCheckbox.off('change.playScrolledMuted').on('change.playScrolledMuted', function() {
			if ($playScrolledCheckbox.is(':checked') && !$(this).is(':checked')) {
				$(this).prop('checked', true);
				$mutedHidden.val('1');
			}
		});

		$loopCheckbox.off('change.playScrolledLoop').on('change.playScrolledLoop', function() {
			if ($playScrolledCheckbox.is(':checked') && !$(this).is(':checked')) {
				$(this).prop('checked', true);
				$loopHidden.val('1');
			}
		});
	}

	function initialize_field($field) {

		const $fileInput = $field.find('.nsz-cloudflare-stream-file');
		const $closeModal = $field.find('.nsz-cloudflare-stream-close-modal');
		const $browseModal = $field.find('.nsz-cloudflare-stream-browse-modal');
		const $clearVideo = $field.find('.nsz-cloudflare-stream-clear-video');
		const $generateCaptions = $field.find('.nsz-cloudflare-stream-generate-captions');

		$fileInput.off('change');

		handleAutoplayMutedRelationship($field);
		handlePlayScrolledIntoViewRelationship($field);

		// Reflect the current caption status for whatever video is already loaded in the field.
		refreshCaptionStatus($field.find('.cloudflare-stream-wrapper'));

		$generateCaptions.off('click').on('click', function (e) {
			e.preventDefault();

			const $button = $(this);
			const cfs_wrap = $button.closest('.cloudflare-stream-wrapper');
			const status_area = cfs_wrap.find('.cloudflare-stream-captions-status');
			const language = cfs_wrap.data('captionLanguage') || 'en';
			const video_id = extractVideoId(cfs_wrap.find('.data-hls').val());

			if (!video_id) {
				status_area.addClass('error').text('No uploaded video found to generate captions for.').show();
				return;
			}

			runCaptionGeneration($field, $button, video_id, language, status_area);
		});

		// Delete a video via WP AJAX proxy
		function deleteCloudflareVideo(videoId, listItem, cfs_wrap) {
			const videoName = sanitizeHTML(listItem.find('strong').text());
			if (!videoId || !window.confirm(`Are you sure you want to delete "${videoName}"?`)) {
				return;
			}

			cfAjax('nsz_cfstream_delete_video', { video_id: videoId }).then(function (response) {
				if (!response || !response.success) {
					cfs_wrap.find('.cloudflare-stream-error')
						.html('Error deleting video: ' + cfErrorMessage(response))
						.show();
					return;
				}
				listItem.remove();
				cfs_wrap.find('.cloudflare-stream-success')
					.html('Video deleted successfully')
					.show()
					.delay(3000)
					.fadeOut();
			}).catch(function (error) {
				console.error(error);
				cfs_wrap.find('.cloudflare-stream-error')
					.html('Error deleting video')
					.show();
			});
		}

		$closeModal.on('click', function(e) {
			e.preventDefault();
			$(this).closest('.cloudflare-stream-wrapper')
				.find('.nsz-cloudflare-stream-modal')
				.attr('open', false);
		});

		// Browse existing videos via WP AJAX proxy
		$browseModal.on('click', function (e) {
			e.preventDefault();

			const cfs_wrap = $(this).closest('.cloudflare-stream-wrapper');
			const error_area = cfs_wrap.find('.cloudflare-stream-error');

			cfs_wrap.find('.nsz-cloudflare-stream-search').remove();

			const searchBox = $('<input type="text" class="nsz-cloudflare-stream-search" placeholder="Search videos..." style="width: 100%; margin-bottom: 1rem;">');
			const modalListing = cfs_wrap.find('.nsz-cloudflare-stream-modal-listing');
			modalListing.before(searchBox);

			cfAjax('nsz_cfstream_list_videos').then(function (data) {
				if (!data || !data.success) {
					error_area.html('Cloudflare API error: ' + cfErrorMessage(data)).show();
					return;
				}

				if (data.result.length) {
					let video_list = cfs_wrap.find('.nsz-cloudflare-stream-modal-listing');
					video_list.html('');

					searchBox.on('input', function() {
						const searchTerm = $(this).val().toLowerCase();
						const filteredResults = data.result.filter(video =>
							video.meta.name.toLowerCase().includes(searchTerm)
						);

						currentPage = 1;
						const totalFilteredPages = Math.ceil(filteredResults.length / itemsPerPage);

						paginationContainer.html('');
						for (let i = 1; i <= totalFilteredPages; i++) {
							const pageButton = $(`<button class="button-${i === currentPage ? 'primary' : 'secondary'} page-button ${i === currentPage ? 'active' : ''}">${i}</button>`);
							pageButton.on('click', function(e) {
								e.preventDefault();
								currentPage = i;
								displayVideosForPage(currentPage, filteredResults);
								paginationContainer.find('.page-button').removeClass('active button-primary').addClass('button-secondary');
								$(this).removeClass('button-secondary').addClass('active button-primary');
							});
							paginationContainer.append(pageButton);
						}

						displayVideosForPage(1, filteredResults);
					});

					cfs_wrap.find('.nsz-cloudflare-stream-pagination-controls').remove();

					let paginationContainer = $('<div class="nsz-cloudflare-stream-pagination-controls"></div>');
					let currentPage = 1;
					const itemsPerPage = 50;
					const totalPages = Math.ceil(data.result.length / itemsPerPage);

					function displayVideosForPage(pageNum, results = data.result) {
						video_list.html('');
						const startIndex = (pageNum - 1) * itemsPerPage;
						const endIndex = Math.min(startIndex + itemsPerPage, results.length);

						for (let i = startIndex; i < endIndex; i++) {
							const video = results[i];
							let uploadDate = new Date(video.uploaded);
							let formattedDate = uploadDate.toLocaleDateString('en-US', {
								month: 'numeric',
								day: 'numeric',
								year: 'numeric'
							}) + ' ' + uploadDate.toLocaleTimeString('en-US', {
								hour: 'numeric',
								minute: '2-digit',
								hour12: true
							}).toLowerCase();
							let list_item = $('<li class="nsz-cloudflare-stream-modal-item" data-video-id="' + sanitizeHTML(video.uid) + '"><img src="' + sanitizeHTML(video.thumbnail) + '" alt="' + sanitizeHTML(video.meta.name) + '"><div><strong>File:</strong> ' + sanitizeHTML(video.meta.name) + ' <br /><strong>Duration:</strong> ' + sanitizeHTML(String(video.duration)) + 'sec <br /><strong>Uploaded:</strong> ' + sanitizeHTML(formattedDate) + '<br /><button style="margin-right: 1.25rem; margin-top: .35rem;" class="button-primary nsz-select-video">Select</button><button style="margin-top: .35rem;" class="button-secondary nsz-delete-video">Delete</button></div></li>');

							list_item.find('.nsz-delete-video').on('click', function (e) {
								e.preventDefault();
								deleteCloudflareVideo(video.uid, list_item, cfs_wrap);
							});

							list_item.find('.nsz-select-video').on('click', function (e) {
								e.preventDefault();
								cfs_wrap.find('.data-hls').val(video.playback.hls);
								cfs_wrap.find('.data-dash').val(video.playback.dash);
								cfs_wrap.find('.data-thumbnail').val(video.thumbnail);
								cfs_wrap.find('.data-preview').val(video.preview);
								cfs_wrap.find('.data-filename').val(video.meta.name);
								cfs_wrap.find('.data-filename-display').text(video.meta.name);
								cfs_wrap.find('.cloudflare-video-details').show();
								cfs_wrap.find('.cloudflare-video-thumbnail-preview').attr('src', video.thumbnail);
								cfs_wrap.find('.wrap-upload-field').hide();
								cfs_wrap.find('.nsz-cloudflare-stream-modal').attr('open', false);

								refreshCaptionStatus(cfs_wrap);
							});

							video_list.append(list_item);
						}
					}

					for (let i = 1; i <= totalPages; i++) {
						const pageButton = $(`<button class="button-${i === currentPage ? 'primary' : 'secondary'} page-button ${i === currentPage ? 'active' : ''}">${i}</button>`);
						pageButton.on('click', function (e) {
							e.preventDefault();
							currentPage = i;
							displayVideosForPage(currentPage);
							paginationContainer.find('.page-button').removeClass('active button-primary').addClass('button-secondary');
							$(this).removeClass('button-secondary').addClass('active button-primary');
						});
						paginationContainer.append(pageButton);
					}

					displayVideosForPage(currentPage);
					video_list.after(paginationContainer);
				}

				cfs_wrap.find('.nsz-cloudflare-stream-modal').attr('open', true);
			}).catch(function (data) {
				console.log(data);
				error_area.html('Error fetching videos from Cloudflare.').show();
			});
		});

		$clearVideo.on('click', function (e) {
			let cfs_wrap = $(this).closest('.cloudflare-stream-wrapper');
			cfs_wrap.find('.data-hls').val('');
			cfs_wrap.find('.data-dash').val('');
			cfs_wrap.find('.data-thumbnail').val('');
			cfs_wrap.find('.data-preview').val('');
			cfs_wrap.find('.data-filename').val('');
			cfs_wrap.find('.data-filename-display').html('');
			cfs_wrap.find('.cloudflare-video-details').hide();
			cfs_wrap.find('.cloudflare-video-thumbnail-preview').attr('src', '');
			cfs_wrap.find('.wrap-upload-field').show();
			cfs_wrap.find('.cloudflare-stream-captions-status').removeClass('ready error').hide();
		});

		$fileInput.on('change', function (e) {

			const cfs_wrap = $(this).closest('.cloudflare-stream-wrapper');
			const error_area = cfs_wrap.find('.cloudflare-stream-error');
			const file = e.target.files[0];

			if (!file || !validateFile(file, error_area)) {
				return;
			}

			const currentUpload = $field.data('currentUpload');
			if (currentUpload) {
				currentUpload.abort();
			}

			if ($field.data('isUploading')) {
				error_area.html('Upload already in progress').show();
				return;
			}

			if (!file.type.includes('video')) {
				error_area.html('Please upload a video file.').show();
				return;
			}

			const hls_input        = cfs_wrap.find('.data-hls');
			const dash_input       = cfs_wrap.find('.data-dash');
			const thumbnail_input  = cfs_wrap.find('.data-thumbnail');
			const preview_input    = cfs_wrap.find('.data-preview');
			const filename_input   = cfs_wrap.find('.data-filename');
			const video_details    = cfs_wrap.find('.cloudflare-video-details');
			const filename_display = cfs_wrap.find('.data-filename-display');
			const success_area     = cfs_wrap.find('.cloudflare-stream-success');
			const progress_wrap    = cfs_wrap.find('.cloudflare-stream-progress-wrap');
			const progress_bar     = cfs_wrap.find('.cloudflare-stream-progress-bar');
			const video_thumbnail  = cfs_wrap.find('.cloudflare-video-thumbnail-preview');
			const video_upload     = cfs_wrap.find('.wrap-upload-field');

			error_area.html('').hide();
			success_area.html('').hide();

			$field.data('isUploading', true);
			let video_id = null;

			// Step 1: ask the server for a pre-authorized direct upload URL. Keeps all
			// credentials server-side; the returned uploadURL needs no auth headers.
			success_area.html('Preparing upload...').show();

			cfAjax('nsz_cfstream_create_upload_url', { file_name: file.name }).catch(function () {
				throw new Error('Failed to initialize upload. Please try again.');
			}).then(function (cfData) {
				if (!cfData || !cfData.result || !cfData.result.uploadURL) {
					throw new Error('Failed to initialize upload: ' + cfErrorMessage(cfData));
				}

				success_area.hide();
				video_id = cfData.result.uid;

				// Step 2: upload the file directly to the pre-authorized URL.
				const upload = uploadFileXhr(cfData.result.uploadURL, file, function (percentage) {
					progress_wrap.show();
					progress_bar.val(percentage);
				});
				$field.data('currentUpload', upload.xhr);
				return upload.promise;
			}).then(function () {
				progress_wrap.hide();
				success_area.html('Video Uploaded! Fetching media URLs...').show();

				// Step 3: fetch video details via the WP AJAX proxy.
				return cfAjax('nsz_cfstream_get_video', { video_id: video_id }).catch(function () {
					throw new Error('Error fetching video URLs from Cloudflare.');
				});
			}).then(function (data) {
				if (!data || !data.result) {
					throw new Error('Upload succeeded but could not fetch video details: ' + cfErrorMessage(data));
				}

				hls_input.val(data.result.playback.hls);
				dash_input.val(data.result.playback.dash);
				thumbnail_input.val(data.result.thumbnail);
				preview_input.val(data.result.preview);
				filename_input.val(data.result.meta.name);
				filename_display.text(data.result.meta.name);
				video_details.show();
				video_thumbnail.attr('src', data.result.thumbnail);

				success_area.html('Upload complete!').show();
				video_upload.hide();

				handleAutoplayMutedRelationship($field);

				const cfs_wrap_for_captions = $field.find('.cloudflare-stream-wrapper');
				if (cfs_wrap_for_captions.data('enableAutoCaptions') == 1) {
					const language = cfs_wrap_for_captions.data('captionLanguage') || 'en';
					runCaptionGeneration(
						$field,
						$field.find('.nsz-cloudflare-stream-generate-captions'),
						video_id,
						language,
						cfs_wrap_for_captions.find('.cloudflare-stream-captions-status')
					);
				}
			}).catch(function (error) {
				progress_wrap.hide();
				console.error(error);
				error_area.html((error && error.message) || 'Upload failed.').show();
			}).finally(function () {
				$field.data('isUploading', false);
				$field.data('currentUpload', null);
			});
		});

	}

	if (typeof acf.add_action !== 'undefined') {
		/**
		 * Run initialize_field when existing fields of this type load,
		 * or when new fields are appended via repeaters or similar.
		 */
		acf.add_action('ready_field/type=cloudflare_stream', initialize_field);
		acf.add_action('append_field/type=cloudflare_stream', initialize_field);
	}
})(jQuery);
