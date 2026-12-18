
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>TruthLens - Free AI Image & Video Detection</title>
<meta name="description" content="TruthLens helps you analyze images and videos to check whether media may be AI-generated or manipulated. Upload your media and view the detection results online.">
<meta property="og:title" content="TruthLens - Free AI Image & Video Detection">
<meta property="og:description" content="Analyze images and videos to check whether media may be AI-generated or manipulated with TruthLens.">
<meta property="og:type" content="website">
<meta property="og:url" content="https://truthlens-cys1.onrender.com/">

<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="TruthLens - Free AI Image & Video Detection">
<meta name="twitter:description" content="Analyze images and videos with TruthLens AI Media Detection.">
    <link rel="icon" type="image/png" href="truthlens-logo.png?v=2">

    <link rel="stylesheet" href="css/style.css">
</head>
<body>

<header class="navbar">
    <div class="logo">Truth<span>Lens.</span></div>

    <nav class="nav-links">
        <a href="#home">Home</a>
        <a href="#about">About</a>
        <a href="#features">Features</a>
        <a href="#upload">Upload</a>
        <a href="history.php">History</a>
    </nav>

    <a href="#upload" class="primary-btn">Get Started ↗</a>
</header>

<main>

<section class="hero" id="home">
    <div class="hero-content">
        <p class="tagline">AI-POWERED MEDIA VERIFICATION</p>

        <h1>
            Discover the Truth<br>
            Behind Every <span>Pixel.</span>
        </h1>

        <p>
            Verify digital media with TruthLens.
            Upload images and videos to begin your media verification journey.
        </p>

        <a href="#upload" class="primary-btn">Analyze Media ↗</a>
    </div>

    <div class="hero-image">
        <div class="scan-card">
            <div class="scan-icon">✦</div>
            <h3>TruthLens AI</h3>
            <p>Media Verification Platform</p>
            <div class="scan-line"></div>
            <span>Ready to Analyze</span>
        </div>
    </div>
</section>

<section class="stats">
    <div>
        <h2>01</h2>
        <p>Upload Media</p>
    </div>
    <div>
        <h2>02</h2>
        <p>Media Processing</p>
    </div>
    <div>
        <h2>03</h2>
        <p>View Results</p>
    </div>
</section>

<section class="about section" id="about">
    <p class="tagline">ABOUT TRUTHLENS</p>
    <h2>Making Digital Media <span>Trustworthy</span></h2>
    <p>
        TruthLens helps users examine images and videos
        for possible AI-generated or manipulated content.
    </p>
</section>

<section class="features section" id="features">
    <p class="tagline">OUR FEATURES</p>
    <h2>Powerful Media Tools</h2>

    <div class="feature-grid">
        <div class="feature-card">
            <h3>Image Upload</h3>
            <p>Upload JPG, PNG and WEBP images.</p>
        </div>

        <div class="feature-card">
            <h3>Video Upload</h3>
            <p>Upload MP4 and WEBM video files.</p>
        </div>

        <div class="feature-card">
            <h3>Upload History</h3>
            <p>View previously uploaded media records.</p>
        </div>

        <div class="feature-card">
            <h3>AI Verification</h3>
            <p>AI-based media prediction.</p>
        </div>
    </div>
</section>

<section class="upload-section section" id="upload">

    <p class="tagline">START VERIFICATION</p>
    <h2>Upload Your <span>Media</span></h2>
    <p>Select an image or video to upload.</p>

    <div class="upload-box">

        <form id="uploadForm"
              action="upload.php"
              method="POST"
              enctype="multipart/form-data">

            <input type="file"
                   id="mediaFile"
                   name="media"
                   accept="image/jpeg,image/png,image/webp,video/mp4,video/webm"
                   required>

            <label for="mediaFile" class="primary-btn">
                Choose Image / Video
            </label>

            <p id="fileName">No file selected</p>

            <p class="file-note">
                Supported: JPG, PNG, WEBP, MP4, WEBM
                <br>Maximum size: 500 MB
            </p>

            <div id="preview"></div>

            <button type="submit"
                    class="primary-btn"
                    id="analyzeBtn"
                    disabled>
                Upload Media ↗
            </button>

        </form>

        <div id="uploadStatus" style="display:none; margin-top:25px;">
            <h3 id="statusText">Uploading media...</h3>

            <progress id="uploadProgress"
                      value="0"
                      max="100"
                      style="width:100%;height:15px;">
            </progress>

            <p id="progressText">0%</p>
        </div>

        <div id="resultBox" style="display:none; margin-top:35px;">

            <div style="padding:25px; background:#101a33; border-radius:15px;">

                <p class="tagline">ANALYSIS COMPLETED</p>

                <h2 id="resultTitle"></h2>

                <div id="resultPreview"></div>

                <h1 id="authenticityScore"></h1>

                <p>Authenticity Score</p>

                <div style="background:#080d1c;height:12px;border-radius:20px;overflow:hidden;">
                    <div id="scoreBar"
                         style="height:100%;width:0%;background:#42d392;">
                    </div>
                </div>

                <p id="resultMessage"></p>

                <h3 id="aiProbability"></h3>

                <p style="font-size:13px;color:#aab5ce;">
                    This percentage is a model prediction,
                    not a guarantee of authenticity.
                </p>

                <a href="history.php" class="primary-btn">
                    View History
                </a>

                <button type="button"
                        class="primary-btn"
                        id="newUploadBtn">
                    Upload Another Media
                </button>

            </div>

        </div>

        <p id="errorMessage"
           style="display:none;color:#ff7070;margin-top:15px;">
        </p>

    </div>

</section>

</main>

<footer>
    <h2>TruthLens.</h2>
    <p>AI Media Verification Project</p>
    <p>© 2026 TruthLens. All Rights Reserved.</p>
</footer>

<script src="js/script.js?v=3"></script>

</body>
</html>
