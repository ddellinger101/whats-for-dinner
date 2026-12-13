// The camera scanner, shared by the shopping and pantry screens.
//
// zxing rather than the browser's BarcodeDetector, which iOS Safari does not
// have. Only the four grocery formats are decoded: it is faster, and it stops
// the odd shelf label or QR code being read as a product.
//
// A code held in front of the camera is decoded many times a second, so the
// same code is ignored until it has been out of view for two seconds. Without
// that, holding a can steady would count it twice.

import { BrowserMultiFormatOneDReader } from '@zxing/browser';
import { BarcodeFormat, DecodeHintType } from '@zxing/library';

const FORMATS = [BarcodeFormat.UPC_A, BarcodeFormat.UPC_E, BarcodeFormat.EAN_13, BarcodeFormat.EAN_8];
const REPEAT_MS = 2000;

export function createScanner({ video, flash, onScan, onState }) {
    const hints = new Map([
        [DecodeHintType.POSSIBLE_FORMATS, FORMATS],
        [DecodeHintType.TRY_HARDER, true],
    ]);
    const reader = new BrowserMultiFormatOneDReader(hints, { delayBetweenScanAttempts: 80 });

    let controls = null;
    let wanted = false;
    let paused = false;
    let last = { code: null, at: 0 };

    const feedback = () => {
        navigator.vibrate?.(60);
        if (!flash) return;
        flash.classList.remove('opacity-0');
        setTimeout(() => flash.classList.add('opacity-0'), 180);
    };

    const handle = (result) => {
        if (!result) return;

        const code = result.getText();
        const now = Date.now();

        // Seen again before it left the frame: the same item, not another.
        if (code === last.code && now - last.at < REPEAT_MS) {
            last.at = now;
            return;
        }
        last = { code, at: now };

        if (paused) return;

        feedback();
        onScan({ code, format: BarcodeFormat[result.getBarcodeFormat()] });
    };

    let stream = null;

    // Frames actually arriving, not just a promise that resolved. A video
    // can report it is playing and still show nothing.
    const showingPicture = (ms) => new Promise((resolve) => {
        const begun = Date.now();
        const check = () => {
            if (video.videoWidth > 0 && !video.paused && video.readyState >= 2) return resolve(true);
            if (Date.now() - begun > ms) return resolve(false);
            setTimeout(check, 100);
        };
        check();
    });

    // The camera is attached and played here rather than by zxing, which
    // swallows a refused play() and reports success anyway: on an iPhone
    // that was a black box saying "Point the camera at a barcode". iOS only
    // plays a camera feed inline when the element is muted as a property,
    // not just as an attribute, and sometimes only after a tap.
    const play = async () => {
        video.muted = true;
        video.defaultMuted = true;
        video.playsInline = true;
        video.setAttribute('muted', '');
        video.setAttribute('playsinline', '');
        if (video.srcObject !== stream) video.srcObject = stream;

        try {
            await video.play();
        } catch {
            return false;
        }

        return showingPicture(2500);
    };

    const decode = async () => {
        if (controls) return;
        controls = await reader.decodeFromVideoElement(video, handle);
    };

    const run = async () => {
        if (await play()) {
            await decode();
            onState?.('running');
        } else {
            onState?.('needs-tap');
        }
    };

    const start = async () => {
        wanted = true;
        if (stream) return run();

        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
            onState?.('unavailable');
            return;
        }

        onState?.('starting');

        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
            });
        } catch (error) {
            stream = null;
            onState?.(error?.name === 'NotAllowedError' || error?.name === 'SecurityError' ? 'denied' : 'unavailable');
            return;
        }

        // Closed or backgrounded while permission was being asked.
        if (!wanted) {
            stopCamera();
            return;
        }

        await run();
    };

    const stopCamera = () => {
        controls?.stop();
        controls = null;
        stream?.getTracks().forEach((track) => track.stop());
        stream = null;
        video.srcObject = null;
    };

    const stop = () => {
        wanted = false;
        stopCamera();
        onState?.('stopped');
    };

    // The camera light should never stay on in a pocket.
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            const keep = wanted;
            stopCamera();
            wanted = keep;
            if (keep) onState?.('stopped');
        } else if (wanted && !stream) {
            start();
        }
    });
    window.addEventListener('pagehide', stopCamera);

    return {
        start,
        stop,
        // A sheet is open: keep the picture, ignore what it sees.
        pause: () => { paused = true; },
        resume: () => { paused = false; last = { code: null, at: 0 }; },
        get running() { return controls !== null; },
        // A tap is what iOS sometimes needs before it will show the camera.
        tap: () => start(),
    };
}

// The camera box and the type-it-in fallback, identical on both screens.
export function mountScanner(root, { onCode }) {
    const video = root.querySelector('[data-scan-video]');
    const flash = root.querySelector('[data-scan-flash]');
    const status = root.querySelector('[data-scan-status]');
    const startButton = root.querySelector('[data-scan-start]');
    const form = root.querySelector('[data-scan-manual]');
    const input = form.querySelector('input');

    const messages = {
        starting: 'Starting the camera…',
        running: 'Point the camera at a barcode',
        stopped: 'Camera off',
        'needs-tap': 'Tap \u201cStart camera\u201d to show the picture',
        denied: 'Camera access was refused. Type the number under the barcode instead.',
        unavailable: 'No camera available here. Type the number under the barcode instead.',
    };

    const scanner = createScanner({
        video,
        flash,
        onScan: ({ code, format }) => onCode(code, format),
        onState: (state) => {
            status.textContent = messages[state] ?? '';
            startButton.hidden = state === 'running' || state === 'starting';
            root.dataset.state = state;
            if (state === 'denied' || state === 'unavailable') input.focus();
        },
    });

    startButton.addEventListener('click', () => scanner.tap());

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const code = input.value.replace(/\D/g, '');
        if (!code) return;
        input.value = '';
        onCode(code, null);
    });

    scanner.start();

    return scanner;
}
