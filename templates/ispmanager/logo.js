(function () {
    var input = document.getElementById('sp-logo'), data = document.getElementById('sp-logo-data'), help = document.getElementById('sp-logo-help');
    if (!input || !data || !help) { return; }
    input.addEventListener('change', function () {
        data.value = '';
        var file = input.files && input.files[0];
        if (!file) { return; }
        if (!/^image\/(png|jpeg|webp)$/.test(file.type)) { help.textContent = 'Only PNG, JPG and WebP pictures are accepted (no SVG).'; input.value = ''; return; }
        var reader = new FileReader(), img = new Image();
        img.onload = function () {
            var scale = Math.min(1, input.dataset.width / img.naturalWidth, input.dataset.height / img.naturalHeight), c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(img.naturalWidth * scale));
            c.height = Math.max(1, Math.round(img.naturalHeight * scale));
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            data.value = c.toDataURL('image/png');
        };
        img.onerror = reader.onerror = function () { help.textContent = 'The picture could not be read. Please save it again as PNG and choose that.'; input.value = ''; };
        reader.onload = function () { img.src = reader.result; }; // a data: address, the only kind this page may show
        reader.readAsDataURL(file);
    });
})();
