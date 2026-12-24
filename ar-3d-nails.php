<?php
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/authorization.php';
require_once __DIR__ . '/backend/csrf.php';
requireCustomer();

/* Optional: reopen a saved design  ->  ar-3d-nails.php?design=ID  */
$initialDesign = null;
$designId = isset($_GET['design']) ? (int)$_GET['design'] : 0;
if ($designId > 0) {
    $uid = (int)$_SESSION['user_id'];
    try {
        $st = $conn->prepare('SELECT id,design_name,nail_color,nail_shape,nail_finish,nail_size,vertical_offset,design_json FROM saved_designs WHERE id=? AND user_id=?');
        $st->bind_param('ii', $designId, $uid);
        $st->execute();
        $initialDesign = $st->get_result()->fetch_assoc() ?: null;
    } catch (Throwable $e) {
        // design_json column not migrated yet -> legacy columns only
        try {
            $st = $conn->prepare('SELECT id,design_name,nail_color,nail_shape,nail_finish,nail_size,vertical_offset FROM saved_designs WHERE id=? AND user_id=?');
            $st->bind_param('ii', $designId, $uid);
            $st->execute();
            $initialDesign = $st->get_result()->fetch_assoc() ?: null;
        } catch (Throwable $e2) { $initialDesign = null; }
    }
}
$jsVersion  = @filemtime(__DIR__ . '/js/ar-3d-nails.js') ?: 1;
$cssVersion = @filemtime(__DIR__ . '/css/ar-tryon.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="<?= h(csrfToken()) ?>">
  <title>AI AR Nail Try-On | Oh My Gracious</title>
  <link rel="stylesheet" href="css/style.css?v=panel1">
  <link rel="stylesheet" href="css/ar-tryon.css?v=<?= (int)$cssVersion ?>">
<link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head>
<body>
<header class="navbar">
  <div class="logo"><img src="assets/oh-my-gracious-logo.png" class="salon-logo-image" alt="" loading="eager"><span class="salon-brand-title">Oh My Gracious</span></div>
  <nav>
    <a href="user-dashboard.php">Dashboard</a>
    <a href="booking.php">Book</a>
    <a href="booking-history.php">History</a>
    <a class="active" href="ar-3d-nails.php">AR Try-On</a>
    <a href="gallery.php">Our work</a>
    <a href="account.php">My Account</a>
    <a href="logout.php" class="logout-btn">Sign out</a>
  </nav>
</header>

<main class="page-wrap">
  <div class="page-heading">
    <div>
      <p class="eyebrow">AI NAIL SEGMENTATION + HAND TRACKING</p>
      <h1>Virtual Nail Try-On</h1>
      <p>
        Pick a shade, finish and nail art, then see it on your real nails in live video or on an uploaded photo.
        For best results use bright front lighting, show the back of your hand, and spread your fingers slightly.
      </p>
    </div>
  </div>

  <div class="ar-layout">
    <section class="panel ar-stage-panel">
      <div class="ar-ai-status" id="aiStatusCard" aria-live="polite">
        <span class="ar-status-dot loading" id="aiStatusDot"></span>
        <div>
          <strong id="aiStatus">Loading AI nail model…</strong>
          <small id="aiMetrics">The model is about 46 MB on first load.</small>
        </div>
      </div>
      <div class="ar-model-progress" id="modelProgressWrap"><div class="ar-model-progress-bar" id="modelProgressBar"></div></div>

      <div class="ar-stage" id="arStage">
        <video id="inputVideo" autoplay playsinline muted></video>
        <canvas id="arCanvas"></canvas>
        <div class="ar-empty" id="arEmpty">
          <strong>Try shades on your own hands</strong>
          <span>Start your camera for a live try-on, or upload a photo of your hand.</span>
        </div>
        <div class="ar-guide" id="arGuide" aria-live="polite">Keep nails visible, steady, and well-lit</div>
      </div>

      <div class="ar-compare hidden" id="compareWrap">
        <span>Before</span>
        <input type="range" id="compareSlider" min="5" max="95" value="50" aria-label="Before and after position">
        <span>After</span>
      </div>

      <div class="ar-toolbar">
        <button class="btn primary" id="startBtn">Start Camera</button>
        <button class="btn ghost" id="flipBtn" disabled>Flip Camera</button>
        <button class="btn ghost" id="photoBtn" type="button">Upload Photo</button>
        <input type="file" id="photoInput" accept="image/*" class="hidden">
        <button class="btn ghost" id="captureBtn" disabled>Capture</button>
      </div>

      <div class="ar-live-stats" role="status" hidden>
        <span id="trackingStatus">Camera off</span>
        <span id="nailCount">0 nails</span>
        <span id="inferenceTime">AI: — ms</span>
        <span id="fpsValue">— fps</span>
      </div>

      <div class="ar-capture hidden" id="capturedWrap">
        <img id="capturedImage" class="captured-image" alt="Captured try-on preview">
        <div class="button-row">
          <a class="btn secondary small" id="downloadBtn" download="nail-tryon.png">Download</a>
          <button class="btn secondary small hidden" id="shareBtn" type="button">Share</button>
        </div>
      </div>
    </section>

    <aside class="panel controls-panel">
      <h2>Design your nails</h2>

      <label for="designName">Design Name</label>
      <input id="designName" value="My AR Nail Design" maxlength="120">

      <div class="ctl-title"><span>Shade library</span><small id="shadeName">&nbsp;</small></div>
      <div class="chip-scroll" id="shadeFilters" role="group" aria-label="Shade families"></div>
      <div class="shade-grid" id="shadeGrid"></div>

      <div class="ctl-title"><span>Nail shape</span></div>
      <select id="nailShape" aria-label="Nail shape">
        <option value="natural" selected>Natural (my own nail shape)</option>
        <option value="oval">Oval</option>
        <option value="round">Rounded</option>
        <option value="almond">Almond</option>
        <option value="stiletto">Stiletto</option>
        <option value="coffin">Ballerina</option>
        <option value="square">Square</option>
      </select>

      <div class="ctl-title"><span>Nail length</span></div>
      <div class="length-seg" id="lengthSeg" role="group" aria-label="Nail length">
        <button type="button" data-len="short" aria-pressed="false"><i class="len-ic s"></i>Short</button>
        <button type="button" data-len="medium" aria-pressed="true"><i class="len-ic m"></i>Medium</button>
        <button type="button" data-len="long" aria-pressed="false"><i class="len-ic l"></i>Long</button>
        <select id="nailLength" aria-label="Nail length" hidden>
          <option value="short">Short</option>
          <option value="medium" selected>Medium</option>
          <option value="long">Long</option>
        </select>
      </div>

      <div class="ctl-title"><span>Salon designs</span><small id="designName2">None</small></div>
      <div class="design-grid" id="designGrid" role="group" aria-label="Salon nail designs"></div>

      <div class="ctl-title"><span>Apply to</span><small>tap a finger for custom nails</small></div>
      <div class="finger-targets" id="fingerTargets" role="group" aria-label="Apply to which nails"></div>

      <div class="ctl-title"><span>Color &amp; finish</span></div>
      <div class="color-row">
        <input type="color" id="nailColor" value="#d98a9b" aria-label="Custom color">
        <select id="nailFinish" aria-label="Finish">
          <option value="natural">Natural (sheer)</option>
          <option value="glossy" selected>Glossy gel</option>
          <option value="matte">Matte</option>
          <option value="chrome">Chrome</option>
          <option value="pearl">Pearl</option>
          <option value="cateye">Cat-eye</option>
          <option value="glitter">Glitter</option>
          <option value="holo">Holographic</option>
        </select>
      </div>

      <div class="ctl-title"><span>Nail art</span></div>
      <div class="two-col">
        <div>
          <label for="nailArt">Style</label>
          <select id="nailArt">
            <option value="solid">Solid</option>
            <option value="french">French tip</option>
            <option value="ombre">Ombré</option>
            <option value="design">Salon design</option>
          </select>
        </div>
        <div id="color2Wrap" class="hidden">
          <label for="nailColor2">Tip / second color</label>
          <input type="color" id="nailColor2" value="#ffffff">
        </div>
      </div>

      <label for="polishStrength" style="margin-top:14px">Opacity <span id="strengthValue">92%</span></label>
      <input type="range" id="polishStrength" min="35" max="100" step="1" value="92">

      <details class="ar-advanced-controls">
        <summary>AI mask tuning</summary>
        <label for="detectionConfidence">Detection Confidence <span id="confidenceValue">20%</span></label>
        <input type="range" id="detectionConfidence" min="10" max="60" step="1" value="20">
        <p class="field-help">Lower this slightly if nails are missed. Very low values may detect skin or objects.</p>

        <label for="maskThreshold">Mask Coverage <span id="thresholdValue">42%</span></label>
        <input type="range" id="maskThreshold" min="28" max="70" step="1" value="42">
        <p class="field-help">Lower values cover more edge pixels; higher values make the boundary stricter.</p>

        <label for="coverageBoost">Edge Coverage Boost <span id="boostValue">1 px</span></label>
        <input type="range" id="coverageBoost" min="0" max="4" step="1" value="1">

        <label for="edgeSoftness">Edge Softness <span id="softnessValue">1.2 px</span></label>
        <input type="range" id="edgeSoftness" min="0" max="3" step="0.2" value="1.2">

        <label for="showMask">Diagnostic View</label>
        <select id="showMask">
          <option value="no">Polish preview</option>
          <option value="yes">Show AI mask in green</option>
        </select>
      </details>

      <details class="ar-advanced-controls">
        <summary>Camera, compare &amp; debug</summary>
        <label for="cameraQuality">Camera quality</label>
        <select id="cameraQuality">
          <option value="fast" selected>Fast (640×480)</option>
          <option value="balanced">Balanced (960×720)</option>
          <option value="sharp">Sharp (1280×960)</option>
        </select>
        <p class="field-help">Applies the next time the camera starts. Higher quality gives sharper nail edges but needs a faster device.</p>

        <label class="check-row"><input type="checkbox" id="compareToggle"><span>Before / after slider</span></label>

        <label for="showDebug" style="margin-top:12px">Show hand landmarks</label>
        <select id="showDebug"><option value="no">Off</option><option value="yes">On</option></select>
      </details>

      <details class="ar-advanced-controls">
        <summary>Landmark fallback</summary>
        <p class="ar-fallback-note">Only used if the AI model is unavailable or has not found nails yet.</p>
        <label for="nailSize">Fallback size</label>
        <input type="range" id="nailSize" min="0.65" max="1.7" step="0.05" value="1.0">
        <label for="verticalOffset">Fallback vertical calibration</label>
        <input type="range" id="verticalOffset" min="-60" max="60" step="1" value="0">
        <label class="check-row"><input type="checkbox" id="useFallback"><span>Use fallback when AI has no nail mask</span></label>
      </details>

      <div class="button-row" style="margin-top:16px">
        <button class="btn primary" id="saveBtn" style="flex:1" hidden>Save Design</button>
        <button class="btn ghost" id="resetBtn" type="button">Reset</button>
      </div>
      <div id="arMessage" class="alert hidden" role="status"></div>
      <a class="btn secondary full hidden" id="bookLink" href="booking.php">Book this look</a>

      <p class="field-help">
        Results depend on lighting, focus, nail length, polish already on the nail and camera quality.
        Your camera video is processed on your device and is never uploaded unless you save a preview image.
      </p>
    </aside>
  </div>
</main>

<?php if ($initialDesign): ?>
<script type="application/json" id="initialDesign"><?= json_encode($initialDesign, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/onnxruntime-web@1.20.1/dist/ort.all.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@mediapipe/hands@0.4.1675469240/hands.js"></script>
<script src="js/ar-3d-nails.js?v=<?= (int)$jsVersion ?>"></script>
<script src="js/site-ui.js?v=7" defer></script></body>
</html>
