jQuery(document).ready(function($) {
	var data = window.comproStoryVisibility || {};
	var visibilityLabels = data.labels || {};
	
	// Find the default visibility section and replace it
	var $defaultVisibility = $('.misc-pub-section').has('#post-visibility-display');
	
	// Store original visibility value
	var originalVisibility = data.current;
	
	if ($defaultVisibility.length) {
		// Hide the default visibility section
		$defaultVisibility.hide();
		
		// Get template and copy it using jQuery
		var template = document.getElementById('tmpl-compro-custom-visibility');
		if (template && template.content) {
			// Clone template content
			var templateContent = template.content.cloneNode(true);
			// Convert to jQuery object and append
			var $templateContent = $(templateContent);
			$defaultVisibility.after($templateContent);
		}
		
		// Handle edit/save/cancel
		$(document).on('click', '.edit-compro-visibility', function(e) {
			e.preventDefault();
			// Store the current selected value before editing
			originalVisibility = $('input[name="compro_post_visibility"]:checked').val();
			$('#compro-visibility-select').slideDown();
			$(this).hide();
		});

		$(document).on('click', '.cancel-compro-visibility, .save-compro-visibility', function(e) {
			e.preventDefault();
			
			if ($(this).hasClass('cancel-compro-visibility')) {
				// Restore original selected value
				$('input[name="compro_post_visibility"]').prop('checked', false);
				$('input[name="compro_post_visibility"][value="' + originalVisibility + '"]').prop('checked', true);
				// Restore original display text
				$('.compro-visibility-display').text(visibilityLabels[originalVisibility] || visibilityLabels['public']);
			} else if ($(this).hasClass('save-compro-visibility')) {
				// Update original visibility for next edit
				var selected = $('input[name="compro_post_visibility"]:checked').val();
				originalVisibility = selected;
				$('.compro-visibility-display').text(visibilityLabels[selected] || visibilityLabels['public']);
			}
			
			$('#compro-visibility-select').slideUp();
			$('.edit-compro-visibility').show();
		});
	}
});
