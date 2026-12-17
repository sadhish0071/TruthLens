
const mediaFile = document.getElementById("mediaFile");
const fileName = document.getElementById("fileName");
const preview = document.getElementById("preview");
const uploadForm = document.getElementById("uploadForm");
const uploadBtn = document.getElementById("analyzeBtn");

const uploadStatus = document.getElementById("uploadStatus");
const statusText = document.getElementById("statusText");
const uploadProgress = document.getElementById("uploadProgress");
const progressText = document.getElementById("progressText");

const resultBox = document.getElementById("resultBox");
const resultTitle = document.getElementById("resultTitle");
const resultPreview = document.getElementById("resultPreview");
const authenticityScore = document.getElementById("authenticityScore");
const resultMessage = document.getElementById("resultMessage");
const aiProbability = document.getElementById("aiProbability");
const scoreBar = document.getElementById("scoreBar");

const errorMessage = document.getElementById("errorMessage");
const newUploadBtn = document.getElementById("newUploadBtn");

let selectedPreviewURL = null;

mediaFile.addEventListener("change", function () {

    preview.innerHTML = "";
    resultBox.style.display = "none";
    errorMessage.style.display = "none";

    if (selectedPreviewURL) {
        URL.revokeObjectURL(selectedPreviewURL);
        selectedPreviewURL = null;
    }

    if (!this.files.length) {
        fileName.textContent = "No file selected";
        uploadBtn.disabled = true;
        return;
    }

    const file = this.files[0];

    const allowedTypes = [
        "image/jpeg",
        "image/png",
        "image/webp",
        "video/mp4",
        "video/webm"
    ];

    if (!allowedTypes.includes(file.type)) {
        showError("Please select a supported image or video.");
        this.value = "";
        fileName.textContent = "No file selected";
        uploadBtn.disabled = true;
        return;
    }

    if (file.size > 500 * 1024 * 1024) {
        showError("File size must be below 500 MB.");
        this.value = "";
        fileName.textContent = "No file selected";
        uploadBtn.disabled = true;
        return;
    }

    fileName.textContent = file.name;
    uploadBtn.disabled = false;

    selectedPreviewURL = URL.createObjectURL(file);

    if (file.type.startsWith("image/")) {

        const img = document.createElement("img");
        img.src = selectedPreviewURL;
        img.style.width = "100%";
        img.style.maxHeight = "300px";
        img.style.objectFit = "contain";
        img.style.marginTop = "15px";

        preview.appendChild(img);

    } else {

        const video = document.createElement("video");
        video.src = selectedPreviewURL;
        video.controls = true;
        video.style.width = "100%";
        video.style.maxHeight = "300px";
        video.style.marginTop = "15px";

        preview.appendChild(video);
    }
});

uploadForm.addEventListener("submit", function (event) {

    event.preventDefault();

    if (!mediaFile.files.length) {
        showError("Please select an image or video.");
        return;
    }

    const formData = new FormData(uploadForm);

    uploadBtn.disabled = true;
    uploadBtn.textContent = "Uploading...";

    errorMessage.style.display = "none";
    resultBox.style.display = "none";
    uploadStatus.style.display = "block";

    statusText.textContent = "Uploading media...";
    uploadProgress.value = 0;
    progressText.textContent = "0%";

    const xhr = new XMLHttpRequest();

    xhr.open("POST", "upload.php", true);
    xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");

    xhr.upload.addEventListener("progress", function (event) {

        if (event.lengthComputable) {

            const percent = Math.round(
                (event.loaded / event.total) * 100
            );

            uploadProgress.value = percent;
            progressText.textContent = percent + "%";

            if (percent === 100) {
                statusText.textContent =
                    "Upload complete. AI analysis in progress...";
            }
        }
    });

    xhr.onload = function () {

        uploadStatus.style.display = "none";

        let data;

        try {
            data = JSON.parse(xhr.responseText);
        } catch (error) {
            finishButton();
            showError("Invalid server response. Check upload.php.");
            return;
        }

        if (xhr.status === 200 && data.success) {

            displayResult(data);

        } else {

            showError(data.message || "Upload failed.");
        }

        finishButton();
    };

    xhr.onerror = function () {
        uploadStatus.style.display = "none";
        finishButton();
        showError("Network error. Please try again.");
    };

    xhr.send(formData);
});

function displayResult(data) {

    resultBox.style.display = "block";

    resultTitle.textContent = data.result_title;

    const authenticity = Number(data.authenticity_score);
    const probability = Number(data.ai_probability);

    authenticityScore.textContent =
        authenticity.toFixed(2) + "%";

    aiProbability.textContent =
        "AI Probability: " + probability.toFixed(2) + "%";

    resultMessage.textContent = data.result_message;

    scoreBar.style.width =
        Math.max(0, Math.min(100, authenticity)) + "%";

    resultPreview.innerHTML = "";

    if (data.file_type.startsWith("image/")) {

        const img = document.createElement("img");
        img.src = data.file_path;
        img.alt = "Analyzed image";
        img.style.width = "100%";
        img.style.maxHeight = "350px";
        img.style.objectFit = "contain";

        resultPreview.appendChild(img);

    } else {

        const video = document.createElement("video");
        video.src = data.file_path;
        video.controls = true;
        video.style.width = "100%";
        video.style.maxHeight = "350px";

        resultPreview.appendChild(video);
    }

    resultBox.scrollIntoView({
        behavior: "smooth",
        block: "center"
    });
}

function showError(message) {
    errorMessage.textContent = message;
    errorMessage.style.display = "block";
}

function finishButton() {
    uploadBtn.disabled = false;
    uploadBtn.textContent = "Upload Media ↗";
}

newUploadBtn.addEventListener("click", function () {

    uploadForm.reset();

    preview.innerHTML = "";
    resultPreview.innerHTML = "";

    fileName.textContent = "No file selected";

    resultBox.style.display = "none";
    uploadStatus.style.display = "none";
    errorMessage.style.display = "none";

    uploadBtn.disabled = true;
    uploadBtn.textContent = "Upload Media ↗";

    uploadProgress.value = 0;
    progressText.textContent = "0%";

    if (selectedPreviewURL) {
        URL.revokeObjectURL(selectedPreviewURL);
        selectedPreviewURL = null;
    }

    document.getElementById("upload").scrollIntoView({
        behavior: "smooth"
    });
});
