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

	function validateVttFile(file, error_area) {
		if (!/\.vtt$/i.test(file.name || '')) {
			error_area.html('Please upload a .vtt caption file.').show();
			return false;
		}

		const maxSize = 1024 * 1024 * 2; // 2MB
		if (file.size > maxSize) {
			error_area.html('The .vtt file is too large (2MB max).').show();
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

	// Pulls the 32-hex-char video UID out of a stored HLS/DASH URL (the field only
	// persists the URL, not the raw ID).
	function extractVideoId(url) {
		const match = (url || '').match(/[0-9a-f]{32}/i);
		return match ? match[0] : null;
	}

	// Derives the shared caption-UI context (wrapper, status area, generate/remove
	// buttons, configured language, video UID) from any element inside a
	// cloudflare_stream field instance. Used everywhere these are needed so nothing
	// re-derives the same values independently.
	function getCaptionContext(el) {
		const cfsWrap = $(el).closest('.cloudflare-stream-wrapper');
		return {
			cfsWrap: cfsWrap,
			statusArea: cfsWrap.find('.cloudflare-stream-captions-status'),
			generateButton: cfsWrap.find('.nsz-cloudflare-stream-generate-captions'),
			removeButton: cfsWrap.find('.nsz-cloudflare-stream-remove-caption'),
			language: cfsWrap.data('captionLanguage') || 'en',
			videoId: extractVideoId(cfsWrap.find('.data-hls').val()),
		};
	}

	function cfAjax(action, data) {
		// jQuery's Deferred/jqXHR never implemented .finally(), so wrap it in a real Promise.
		return Promise.resolve($.ajax({
			type: "POST",
			url: ajaxurl,
			data: Object.assign({ action: action, nonce: nsz_cloudflare_stream.nonce }, data || {}),
			timeout: 30000,
		}));
	}

	// Same as cfAjax, but posts a file as multipart/form-data instead of JSON-ish fields.
	function cfAjaxUpload(action, data, file) {
		const formData = new FormData();
		formData.append('action', action);
		formData.append('nonce', nsz_cloudflare_stream.nonce);
		Object.keys(data || {}).forEach(function (key) {
			formData.append(key, data[key]);
		});
		formData.append('file', file);

		return Promise.resolve($.ajax({
			type: "POST",
			url: ajaxurl,
			data: formData,
			processData: false,
			contentType: false,
			timeout: 30000,
		}));
	}

	/**
	 * Uploads a file via XHR POST to a pre-authorized (already credentialed) URL.
	 * Returns the xhr (for aborting) and a promise that settles on completion.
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
	 * Calls check(attempt) on an interval until it returns { done: true, value } or
	 * maxAttempts is hit, in which case it rejects with timeoutMessage.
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

	// Polls until Cloudflare finishes encoding (readyToStream) — captions can't start before then.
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

	// Polls the caption list until the language reaches "ready" or "error". Cloudflare
	// has no single-caption status endpoint and — unlike video encoding — no
	// percentage or other granular progress field for caption generation at all, so
	// there's no honest progress signal to surface here beyond the static message
	// already shown by the caller.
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
	 * Generates AI auto-captions for a video, reflecting progress in statusArea. An
	 * existing "ready"/"inprogress" caption is left alone; an "error" one is deleted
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
				: Promise.resolve();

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
			// Let refreshCaptionStatus render the final state — a single source of truth
			// for status text, instead of duplicating its formatting here. Chained (not
			// fire-and-forget) so the button/spinner state in runCaptionGeneration's
			// finally() doesn't flicker ahead of it.
			return refreshCaptionStatus(statusArea.closest('.cloudflare-stream-wrapper')).then(function () {
				return caption;
			});
		}).catch(function (error) {
			console.error('Caption generation error:', error);
			statusArea.addClass('error').text((error && error.message) || 'Error generating captions.').show();
		});
	}

	// Shows the current caption status without starting generation; used on field load
	// and after picking a video from the browse modal.
	function refreshCaptionStatus(cfsWrap) {
		const { statusArea, generateButton, removeButton, language, videoId } = getCaptionContext(cfsWrap);

		if (!videoId) {
			statusArea.hide();
			removeButton.hide();
			return Promise.resolve();
		}

		return cfAjax('nsz_cfstream_list_captions', { video_id: videoId }).then(function (data) {
			if (!data || !data.success) {
				statusArea.hide();
				removeButton.hide();
				return;
			}

			const captions = data.result || [];
			const existing = captions.find(function (c) { return c.language === language; });

			if (!existing) {
				statusArea.removeClass('error ready').text('').hide();
				removeButton.hide();
				generateButton.show();
				return;
			}

			// An uploaded .vtt file always takes priority: Cloudflare already enforces this
			// server-side (uploading replaces any generated caption for the language), so
			// here we just hide Generate while one is active, so it can't be clobbered by
			// accident — Remove Captions is the only way to clear it.
			const isUploadedAndReady = existing.status === 'ready' && !existing.generated;

			statusArea.toggleClass('ready', existing.status === 'ready').toggleClass('error', existing.status === 'error');

			if (isUploadedAndReady && existing.file) {
				// Uploads are synchronous and always "ready" by the time they're listed, so
				// just identify the file — Cloudflare's own label/status wording (used below
				// for the generated path) would be redundant here.
				statusArea.html(
					'<a href="' + existing.file.url + '" target="_blank" rel="noopener">' +
					sanitizeHTML(existing.file.filename) + '</a> (' + sanitizeHTML(existing.file.ago) + ' ago)'
				);
			} else {
				statusArea.text(existing.label + ' (' + existing.status + ')');
			}

			statusArea.show();
			removeButton.show();
			generateButton.toggle(!isUploadedAndReady);
		}).catch(function (error) {
			console.error('Caption status error:', error);
			statusArea.hide();
			removeButton.hide();
		});
	}

	// Toggles the shared WP-core spinner and disables all three caption actions at once,
	// so generate/upload/remove can't race each other and the UI always shows something
	// is in progress.
	function setCaptionsBusy(cfsWrap, isBusy) {
		cfsWrap.find('.cloudflare-stream-captions-spinner').toggleClass('is-active', isBusy);
		cfsWrap.find('.nsz-cloudflare-stream-generate-captions').prop('disabled', isBusy);
		cfsWrap.find('.nsz-cloudflare-stream-remove-caption').prop('disabled', isBusy);
		cfsWrap.find('.nsz-cloudflare-stream-upload-caption').prop('disabled', isBusy);
		cfsWrap.find('.nsz-cloudflare-stream-upload-caption-label').toggleClass('is-disabled', isBusy);
	}

	/**
	 * Starts caption generation, managing the busy flag so the manual button and the
	 * auto-trigger-after-upload can't race each other. No-ops if already running.
	 * setCaptionsBusy already disables the Generate button itself, so this doesn't
	 * need its own button reference.
	 */
	function runCaptionGeneration($field, videoId, language, statusArea) {
		if ($field.data('isGeneratingCaptions')) {
			return;
		}

		const cfsWrap = statusArea.closest('.cloudflare-stream-wrapper');
		$field.data('isGeneratingCaptions', true);
		setCaptionsBusy(cfsWrap, true);

		generateCaptionsForVideo(videoId, language, statusArea).finally(function () {
			$field.data('isGeneratingCaptions', false);
			setCaptionsBusy(cfsWrap, false);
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
		const $uploadCaption = $field.find('.nsz-cloudflare-stream-upload-caption');
		const $removeCaption = $field.find('.nsz-cloudflare-stream-remove-caption');

		$fileInput.off('change');

		handleAutoplayMutedRelationship($field);
		handlePlayScrolledIntoViewRelationship($field);

		// Reflect the caption status for whatever video is already loaded in the field.
		refreshCaptionStatus($field.find('.cloudflare-stream-wrapper'));

		$generateCaptions.off('click').on('click', function (e) {
			e.preventDefault();

			const ctx = getCaptionContext(this);
			if (!ctx.videoId) {
				ctx.statusArea.addClass('error').text('No uploaded video found to generate captions for.').show();
				return;
			}

			runCaptionGeneration($field, ctx.videoId, ctx.language, ctx.statusArea);
		});

		// Uploading a .vtt file always takes priority: Cloudflare replaces any existing
		// (e.g. generated) caption for the language as soon as the upload succeeds.
		$uploadCaption.off('change').on('change', function (e) {
			const input = this;
			const file = input.files && input.files[0];
			if (!file) {
				return;
			}

			const ctx = getCaptionContext(input);

			if (!ctx.videoId) {
				ctx.statusArea.addClass('error').text('No uploaded video found to attach captions to.').show();
				input.value = '';
				return;
			}

			if (!validateVttFile(file, ctx.statusArea)) {
				input.value = '';
				return;
			}

			setCaptionsBusy(ctx.cfsWrap, true);
			ctx.statusArea.removeClass('error ready').text('Uploading ' + sanitizeHTML(file.name) + '...').show();

			cfAjaxUpload('nsz_cfstream_upload_caption', { video_id: ctx.videoId, post_id: $('#post_ID').val() || 0 }, file).then(function (data) {
				if (!data || !data.success) {
					throw new Error(cfErrorMessage(data));
				}
				return refreshCaptionStatus(ctx.cfsWrap);
			}).catch(function (error) {
				console.error('Caption upload error:', error);
				ctx.statusArea.addClass('error').text((error && error.message) || 'Error uploading captions.').show();
			}).finally(function () {
				setCaptionsBusy(ctx.cfsWrap, false);
				input.value = '';
			});
		});

		$removeCaption.off('click').on('click', function (e) {
			e.preventDefault();

			const ctx = getCaptionContext(this);
			if (!ctx.videoId) {
				return;
			}

			setCaptionsBusy(ctx.cfsWrap, true);
			ctx.statusArea.removeClass('error ready').text('Removing captions...').show();

			cfAjax('nsz_cfstream_delete_caption', { video_id: ctx.videoId, language: ctx.language }).then(function (data) {
				if (!data || !data.success) {
					throw new Error(cfErrorMessage(data));
				}
				return refreshCaptionStatus(ctx.cfsWrap);
			}).catch(function (error) {
				console.error('Caption removal error:', error);
				ctx.statusArea.addClass('error').text((error && error.message) || 'Error removing captions.').show();
			}).finally(function () {
				setCaptionsBusy(ctx.cfsWrap, false);
			});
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

			// Step 1: get a pre-authorized upload URL from the server (credentials stay server-side).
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

				const captionCtx = getCaptionContext($field.find('.cloudflare-stream-wrapper'));
				if (captionCtx.cfsWrap.data('enableAutoCaptions') == 1) {
					runCaptionGeneration($field, video_id, captionCtx.language, captionCtx.statusArea);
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
