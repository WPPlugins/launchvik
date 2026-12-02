jQuery(function ($) {
	$('.launchvik-color').wpColorPicker();

	// "Choose image" buttons: open the media library and fill the target field.
	$('.launchvik-media').on('click', function (e) {
		e.preventDefault();
		var $target = $($(this).data('target'));
		var frame = wp.media({
			title: $(this).data('title'),
			button: { text: launchvikAdmin.useImage },
			library: { type: 'image' },
			multiple: false
		});
		frame.on('select', function () {
			$target.val(frame.state().get('selection').first().toJSON().url).trigger('change');
		});
		frame.open();
	});

	$('.launchvik-clear').on('click', function () {
		$($(this).data('target')).val('').trigger('change');
	});

	// Keep image previews in step with their URL field.
	$('[data-preview]').on('change input', function () {
		var url = $.trim(this.value);
		$($(this).data('preview')).attr('src', url).prop('hidden', !url);
	});

	$('#launchvik-bg-overlay').on('input change', function () {
		$('#launchvik-bg-overlay-value').text(this.value + '%');
	});

	$('.launchvik-copy').on('click', function () {
		var $btn = $(this), input = $btn.siblings('input')[0];
		input.select();
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(input.value);
		} else {
			document.execCommand('copy');
		}
		$btn.text(launchvikAdmin.copied);
		setTimeout(function () { $btn.text(launchvikAdmin.copy); }, 1500);
	});
});
