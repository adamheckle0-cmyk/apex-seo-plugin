/**
 * Apex SEO Cookie Consent — Admin Settings JS
 * Handles repeater fields and colour pickers.
 */
(function ($) {
  'use strict';

  var OPTION = 'eca_cookie_settings';

  $(function () {
    // Initialise colour pickers
    $('.eca-color-picker').wpColorPicker();

    // ── Remove row ──
    $(document).on('click', '.eca-remove-row', function () {
      $(this).closest('.eca-repeater-row').remove();
      reindexAll();
    });

    // ── Add Category ──
    $('#eca-add-category').on('click', function () {
      var container = $('#eca-categories-repeater');
      var idx = container.find('.eca-repeater-row').length;
      var html =
        '<div class="eca-repeater-row" data-index="' + idx + '">' +
          '<div class="eca-repeater-fields">' +
            '<input type="text" name="' + OPTION + '[categories][' + idx + '][slug]" value="" placeholder="slug" class="small-text">' +
            '<input type="text" name="' + OPTION + '[categories][' + idx + '][label]" value="" placeholder="Label" class="regular-text">' +
            '<label><input type="checkbox" name="' + OPTION + '[categories][' + idx + '][required]" value="1"> Required</label>' +
          '</div>' +
          '<textarea name="' + OPTION + '[categories][' + idx + '][description]" rows="2" class="large-text" placeholder="Description shown to visitors"></textarea>' +
          '<button type="button" class="button eca-remove-row">Remove</button>' +
        '</div>';
      container.append(html);
    });

    // ── Add Script ──
    $(document).on('click', '.eca-add-script', function () {
      var cat = $(this).data('category');
      var container = $(this).prev('.eca-scripts-repeater');
      var idx = container.find('.eca-repeater-row').length;
      var html =
        '<div class="eca-repeater-row">' +
          '<input type="text" name="' + OPTION + '[category_scripts][' + cat + '][' + idx + '][name]" value="" placeholder="Script name" class="regular-text">' +
          '<input type="text" name="' + OPTION + '[category_scripts][' + cat + '][' + idx + '][src_pattern]" value="" placeholder="URL pattern (e.g. googletagmanager.com)" class="regular-text">' +
          '<textarea name="' + OPTION + '[category_scripts][' + cat + '][' + idx + '][inline_snippet]" rows="3" class="large-text code" placeholder="Inline JS snippet (injected after consent)"></textarea>' +
          '<button type="button" class="button eca-remove-row">Remove</button>' +
        '</div>';
      container.append(html);
    });

    // ── Add Cookie (inventory) ──
    $('#eca-add-cookie').on('click', function () {
      var container = $('#eca-inventory-repeater');
      var idx = container.find('.eca-repeater-row').length;

      // Build category options from existing categories repeater
      var catOptions = '';
      $('#eca-categories-repeater .eca-repeater-row').each(function () {
        var slug = $(this).find('input[name*="[slug]"]').val();
        var label = $(this).find('input[name*="[label]"]').val();
        if (slug) {
          catOptions += '<option value="' + slug + '">' + (label || slug) + '</option>';
        }
      });

      var html =
        '<div class="eca-repeater-row">' +
          '<div class="eca-repeater-fields">' +
            '<input type="text" name="' + OPTION + '[cookie_inventory][' + idx + '][cookie_name]" value="" placeholder="Cookie name" class="regular-text">' +
            '<input type="text" name="' + OPTION + '[cookie_inventory][' + idx + '][provider]" value="" placeholder="Provider" class="regular-text">' +
            '<input type="text" name="' + OPTION + '[cookie_inventory][' + idx + '][purpose]" value="" placeholder="Purpose" class="large-text">' +
            '<select name="' + OPTION + '[cookie_inventory][' + idx + '][category]">' + catOptions + '</select>' +
            '<input type="text" name="' + OPTION + '[cookie_inventory][' + idx + '][duration]" value="" placeholder="Duration" class="small-text">' +
            '<select name="' + OPTION + '[cookie_inventory][' + idx + '][type]">' +
              '<option value="First-party">First-party</option>' +
              '<option value="Third-party">Third-party</option>' +
            '</select>' +
          '</div>' +
          '<button type="button" class="button eca-remove-row">Remove</button>' +
        '</div>';
      container.append(html);
    });

    // ── Reindex names after removal ──
    function reindexAll() {
      // Categories
      $('#eca-categories-repeater .eca-repeater-row').each(function (i) {
        $(this).attr('data-index', i);
        $(this).find('[name]').each(function () {
          var name = $(this).attr('name');
          $(this).attr('name', name.replace(/\[categories\]\[\d+\]/, '[categories][' + i + ']'));
        });
      });

      // Cookie inventory
      $('#eca-inventory-repeater .eca-repeater-row').each(function (i) {
        $(this).find('[name]').each(function () {
          var name = $(this).attr('name');
          $(this).attr('name', name.replace(/\[cookie_inventory\]\[\d+\]/, '[cookie_inventory][' + i + ']'));
        });
      });

      // Scripts per category
      $('.eca-scripts-repeater').each(function () {
        $(this).find('.eca-repeater-row').each(function (i) {
          $(this).find('[name]').each(function () {
            var name = $(this).attr('name');
            $(this).attr('name', name.replace(/\]\[\d+\]\[/, '][' + i + ']['));
          });
        });
      });
    }
  });
})(jQuery);
