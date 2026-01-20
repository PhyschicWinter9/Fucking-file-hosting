/**
 * FastFile API Test Script
 * Single file for testing all FastFile API endpoints
 *
 * Usage:
 *   node test-fastfile-api.js
 *
 * Requirements:
 *   npm install axios form-data
 */

const axios = require('axios');
const FormData = require('form-data');
const fs = require('fs');
const path = require('path');

// Configuration
const FASTFILE_API_URL = 'http://localhost:8000';
const CHUNK_SIZE = 2 * 1024 * 1024; // 2MB

// =============================================
// Test Functions
// =============================================

async function testUploadConfig() {
  console.log('\n📋 Testing: GET /api/upload/config');
  try {
    const response = await axios.get(`${FASTFILE_API_URL}/api/upload/config`);
    console.log('✅ Success:', response.data);
    return response.data;
  } catch (error) {
    console.error('❌ Error:', error.response?.data || error.message);
    return null;
  }
}

async function testSingleUpload() {
  console.log('\n📤 Testing: POST /api/upload (Single File)');

  // Create a small test file
  const testFile = path.join(__dirname, 'test-upload.txt');
  fs.writeFileSync(testFile, 'Hello FastFile! ' + new Date().toISOString());

  try {
    const formData = new FormData();
    formData.append('file', fs.createReadStream(testFile));
    formData.append('expiration_days', '7');

    const response = await axios.post(
      `${FASTFILE_API_URL}/api/upload`,
      formData,
      {
        headers: formData.getHeaders(),
      }
    );

    console.log('✅ Success:', response.data);

    // Cleanup
    fs.unlinkSync(testFile);

    return response.data;
  } catch (error) {
    console.error('❌ Error:', error.response?.data || error.message);
    fs.existsSync(testFile) && fs.unlinkSync(testFile);
    return null;
  }
}

async function testChunkedUploadInit() {
  console.log('\n🔧 Testing: POST /api/upload/init (Chunked Upload Init)');

  try {
    const payload = {
      filename: 'test-video.mp4',
      size: 50 * 1024 * 1024, // 50MB
      chunk_size: CHUNK_SIZE,
      expiration_days: 7,
    };

    console.log('📦 Sending payload:', payload);

    const response = await axios.post(
      `${FASTFILE_API_URL}/api/upload/init`,
      payload,
      {
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
        },
      }
    );

    console.log('✅ Success:', response.data);
    return response.data;
  } catch (error) {
    console.error('❌ Error:');
    console.error('  Status:', error.response?.status);
    console.error('  Data:', JSON.stringify(error.response?.data, null, 2));
    return null;
  }
}

async function testChunkUpload(sessionId) {
  console.log('\n📦 Testing: POST /api/upload/chunk (Upload Chunk)');

  if (!sessionId) {
    console.log('⚠️  Skipped: No session ID provided');
    return null;
  }

  try {
    // Create dummy chunk data - must match CHUNK_SIZE (2MB)
    const chunkData = Buffer.alloc(CHUNK_SIZE, 'A'); // 2MB test chunk

    const formData = new FormData();
    formData.append('session_id', sessionId);
    formData.append('chunk_index', '0');
    formData.append('chunk', chunkData, { filename: 'chunk-0' });

    const response = await axios.post(
      `${FASTFILE_API_URL}/api/upload/chunk`,
      formData,
      {
        headers: formData.getHeaders(),
      }
    );

    console.log('✅ Success:', response.data);
    return response.data;
  } catch (error) {
    console.error('❌ Error:', error.response?.data || error.message);
    return null;
  }
}

async function testSessionStatus(sessionId) {
  console.log('\n📊 Testing: GET /api/upload/session/{sessionId}');

  if (!sessionId) {
    console.log('⚠️  Skipped: No session ID provided');
    return null;
  }

  try {
    const response = await axios.get(
      `${FASTFILE_API_URL}/api/upload/session/${sessionId}`
    );

    console.log('✅ Success:', response.data);
    return response.data;
  } catch (error) {
    console.error('❌ Error:', error.response?.data || error.message);
    return null;
  }
}

async function testFileInfo(fileId) {
  console.log('\n📄 Testing: GET /api/file/{fileId}/info');

  if (!fileId) {
    console.log('⚠️  Skipped: No file ID provided');
    return null;
  }

  try {
    const response = await axios.get(
      `${FASTFILE_API_URL}/api/file/${fileId}/info`
    );

    console.log('✅ Success:', response.data);
    return response.data;
  } catch (error) {
    console.error('❌ Error:', error.response?.data || error.message);
    return null;
  }
}

async function testDeleteFile(fileId, deleteToken) {
  console.log('\n🗑️  Testing: DELETE /api/file/{fileId}');

  if (!fileId || !deleteToken) {
    console.log('⚠️  Skipped: No file ID or delete token provided');
    return null;
  }

  try {
    const response = await axios.delete(
      `${FASTFILE_API_URL}/api/file/${fileId}`,
      {
        headers: {
          'X-Delete-Token': deleteToken,
        },
      }
    );

    console.log('✅ Success:', response.data);
    return response.data;
  } catch (error) {
    console.error('❌ Error:', error.response?.data || error.message);
    return null;
  }
}

async function testFullChunkedUpload() {
  console.log('\n\n🎯 Testing: Full Chunked Upload Flow');
  console.log('=' .repeat(60));

  // Create a test file (30MB)
  const testFile = path.join(__dirname, 'test-large-file.bin');
  const fileSize = 30 * 1024 * 1024; // 30MB

  console.log(`\n📝 Creating test file (${(fileSize / (1024 * 1024)).toFixed(2)}MB)...`);
  const buffer = Buffer.alloc(fileSize);
  for (let i = 0; i < buffer.length; i++) {
    buffer[i] = i % 256;
  }
  fs.writeFileSync(testFile, buffer);
  console.log('✅ Test file created');

  try {
    // Step 1: Initialize
    console.log('\n📤 Step 1: Initialize chunked upload...');
    const totalChunks = Math.ceil(fileSize / CHUNK_SIZE);

    const initResponse = await axios.post(
      `${FASTFILE_API_URL}/api/upload/init`,
      {
        filename: 'test-large-file.bin',
        size: fileSize,
        chunk_size: CHUNK_SIZE,
        expiration_days: 1,
      },
      {
        headers: {
          'Content-Type': 'application/json',
        },
      }
    );

    if (!initResponse.data.success) {
      throw new Error('Init failed: ' + JSON.stringify(initResponse.data));
    }

    const sessionId = initResponse.data.data.session_id;
    console.log(`✅ Session created: ${sessionId}`);
    console.log(`   Total chunks: ${totalChunks}`);

    // Step 2: Upload chunks
    console.log('\n📦 Step 2: Uploading chunks...');
    const fileHandle = fs.openSync(testFile, 'r');

    for (let i = 0; i < totalChunks; i++) {
      const chunkBuffer = Buffer.alloc(CHUNK_SIZE);
      const bytesRead = fs.readSync(fileHandle, chunkBuffer, 0, CHUNK_SIZE, i * CHUNK_SIZE);
      const chunk = chunkBuffer.slice(0, bytesRead);

      const formData = new FormData();
      formData.append('session_id', sessionId);
      formData.append('chunk_index', i.toString());
      formData.append('chunk', chunk, { filename: `chunk-${i}` });

      const chunkResponse = await axios.post(
        `${FASTFILE_API_URL}/api/upload/chunk`,
        formData,
        {
          headers: formData.getHeaders(),
        }
      );

      const progress = ((i + 1) / totalChunks * 100).toFixed(1);
      console.log(`   Chunk ${i + 1}/${totalChunks} uploaded (${progress}%)`);
    }

    fs.closeSync(fileHandle);
    console.log('✅ All chunks uploaded');

    // Step 3: Check session status
    console.log('\n📊 Step 3: Checking session status...');
    const statusResponse = await axios.get(
      `${FASTFILE_API_URL}/api/upload/session/${sessionId}`
    );
    console.log('✅ Session status:', statusResponse.data.data);

    // Step 4: Finalize
    console.log('\n🎉 Step 4: Finalizing upload...');
    const finalizeResponse = await axios.post(
      `${FASTFILE_API_URL}/api/upload/finalize`,
      { session_id: sessionId },
      {
        headers: {
          'Content-Type': 'application/json',
        },
      }
    );

    console.log('✅ Upload finalized!');
    console.log('   File ID:', finalizeResponse.data.data.file_id);
    console.log('   Download URL:', finalizeResponse.data.data.download_url);
    console.log('   Delete Token:', finalizeResponse.data.data.delete_token);

    // Cleanup
    fs.unlinkSync(testFile);

    return finalizeResponse.data.data;
  } catch (error) {
    console.error('\n❌ Full chunked upload failed:');
    console.error('   Status:', error.response?.status);
    console.error('   Error:', JSON.stringify(error.response?.data, null, 2));

    // Cleanup
    fs.existsSync(testFile) && fs.unlinkSync(testFile);

    return null;
  }
}

// =============================================
// Main Test Runner
// =============================================

async function runAllTests() {
  console.log('🚀 FastFile API Test Suite');
  console.log('=' .repeat(60));
  console.log(`API URL: ${FASTFILE_API_URL}`);
  console.log('=' .repeat(60));

  let uploadResult = null;
  let initResult = null;

  // Test 1: Upload Config
  await testUploadConfig();

  // Test 2: Single Upload
  uploadResult = await testSingleUpload();

  // Test 3: File Info
  if (uploadResult?.data?.file_id) {
    await testFileInfo(uploadResult.data.file_id);
  }

  // Test 4: Chunked Upload Init (this is where the bug occurs)
  initResult = await testChunkedUploadInit();

  // Test 5: If init succeeded, try chunk upload
  if (initResult?.data?.session_id) {
    await testChunkUpload(initResult.data.session_id);
    await testSessionStatus(initResult.data.session_id);
  }

  // Test 6: Delete uploaded file
  if (uploadResult?.data?.file_id && uploadResult?.data?.delete_token) {
    await testDeleteFile(uploadResult.data.file_id, uploadResult.data.delete_token);
  }

  // Test 7: Full chunked upload flow (if init worked)
  if (initResult?.data?.session_id) {
    console.log('\n\n⚠️  Init endpoint worked! Testing full chunked upload...');
    const fullUploadResult = await testFullChunkedUpload();

    // Cleanup full upload test
    if (fullUploadResult?.file_id && fullUploadResult?.delete_token) {
      await testDeleteFile(fullUploadResult.file_id, fullUploadResult.delete_token);
    }
  } else {
    console.log('\n\n❌ Chunked upload init failed - skipping full upload test');
    console.log('   This confirms the server-side validation bug.');
  }

  console.log('\n\n' + '=' .repeat(60));
  console.log('✅ Test suite completed');
  console.log('=' .repeat(60));
}

// Run tests
runAllTests().catch(console.error);
