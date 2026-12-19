(function() {
    var tripSelect = document.querySelector('[data-quick-plan-existing-trip]');
    if (!tripSelect) {
        return;
    }

    function selectExistingTripOption() {
        var choice = tripSelect.closest('.quick-plan-choice');
        var radio = choice ? choice.querySelector('input[type="radio"]') : null;
        if (radio) {
            radio.checked = true;
        }
    }

    tripSelect.addEventListener('focus', selectExistingTripOption);
    tripSelect.addEventListener('change', selectExistingTripOption);
}());

(function() {
    var dropZone = document.getElementById('itinerary_drop_zone');
    var fileInput = document.getElementById('itinerary_file');
    var fileName = document.getElementById('itinerary_file_name');

    if (!dropZone || !fileInput || !fileName) {
        return;
    }

    function showFileName() {
        fileName.textContent = fileInput.files && fileInput.files.length
            ? fileInput.files[0].name
            : (window.travelAppIndexData && window.travelAppIndexData.fileLabel) || 'ICS or text file';
    }

    ['dragenter', 'dragover'].forEach(function(eventName) {
        dropZone.addEventListener(eventName, function(event) {
            event.preventDefault();
            dropZone.classList.add('dragging');
        });
    });

    ['dragleave', 'drop'].forEach(function(eventName) {
        dropZone.addEventListener(eventName, function(event) {
            event.preventDefault();
            dropZone.classList.remove('dragging');
        });
    });

    dropZone.addEventListener('drop', function(event) {
        if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length) {
            fileInput.files = event.dataTransfer.files;
            showFileName();
        }
    });

    fileInput.addEventListener('change', showFileName);
}());

(function() {
    var control = document.querySelector('[data-calendar-subscription]');
    if (!control) {
        return;
    }

    var button = control.querySelector('[data-copy-url]');
    var status = control.querySelector('[data-copy-status]');
    if (!button) {
        return;
    }

    var resetTimer = null;
    var lastStatusMessage = '';

    function setCopyStatus(message) {
        if (!status) {
            return;
        }
        if (!message) {
            status.textContent = '';
            return;
        }
        var announced = message === lastStatusMessage ? message + '\u00A0' : message;
        lastStatusMessage = announced;
        status.textContent = announced;
    }

    function confirmCopied() {
        button.textContent = (window.travelAppIndexData && window.travelAppIndexData.copied) || 'Copied!';
        setCopyStatus((window.travelAppIndexData && window.travelAppIndexData.calendarCopied) || 'Calendar subscription link copied.');
        if (resetTimer) {
            window.clearTimeout(resetTimer);
        }
        resetTimer = window.setTimeout(function() {
            button.textContent = (window.travelAppIndexData && window.travelAppIndexData.copyUrl) || 'Copy URL';
            setCopyStatus('');
        }, 1800);
    }

    function reportCopyFailed() {
        button.textContent = (window.travelAppIndexData && window.travelAppIndexData.copyUrl) || 'Copy URL';
        setCopyStatus((window.travelAppIndexData && window.travelAppIndexData.copyFailed) || 'Copy failed.');
        if (resetTimer) {
            window.clearTimeout(resetTimer);
        }
        resetTimer = window.setTimeout(function() {
            setCopyStatus('');
        }, 2500);
    }

    button.addEventListener('click', function() {
        var url = button.getAttribute('data-copy-url') || '';
        if (!url) {
            return;
        }

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(url).then(confirmCopied).catch(reportCopyFailed);
            return;
        }

        reportCopyFailed();
    });
}());
