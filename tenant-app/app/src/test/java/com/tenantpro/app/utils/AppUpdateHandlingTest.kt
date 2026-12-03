package com.tenantpro.app.utils

import com.tenantpro.app.data.model.AppUpdateInfo
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import retrofit2.HttpException
import retrofit2.Response
import java.io.IOException
import java.util.zip.ZipEntry
import java.util.zip.ZipOutputStream

class AppUpdateHandlingTest {
    @get:Rule
    val temporaryFolder = TemporaryFolder()

    @Test
    fun `failed or empty update responses are not reported as up to date`() {
        val error = runCatching {
            availableUpdate(Response.error(503, "{}".toResponseBody()), 7)
        }.exceptionOrNull()
        assertTrue(error is HttpException)
        assertTrue(runCatching { availableUpdate(Response.success(null), 7) }.isFailure)
        assertTrue(runCatching {
            availableUpdate(Response.success(AppUpdateInfo(available = true)), 7)
        }.isFailure)
    }

    @Test
    fun `only a valid newer update is offered`() {
        val update = AppUpdateInfo(available = true, versionCode = 8, downloadUrl = "https://example.com/app.apk")
        assertEquals(update, availableUpdate(Response.success(update), 7))
        assertNull(availableUpdate(Response.success(update), 8))
        assertNull(availableUpdate(Response.success(AppUpdateInfo(available = false)), 7))
    }

    @Test
    fun `html and zip files without a manifest cannot be installed as an update`() {
        val html = temporaryFolder.newFile("challenge.apk").apply { writeText("<html>Verification</html>") }
        val missingManifest = temporaryFolder.newFile("missing.apk")
        ZipOutputStream(missingManifest.outputStream()).use {
            it.putNextEntry(ZipEntry("other"))
            it.closeEntry()
        }
        val apk = temporaryFolder.newFile("valid.apk")
        ZipOutputStream(apk.outputStream()).use {
            it.putNextEntry(ZipEntry("AndroidManifest.xml"))
            it.write(byteArrayOf(1))
            it.closeEntry()
        }

        assertTrue(runCatching { validateDownloadedApk(html) }.exceptionOrNull() is IOException)
        assertTrue(runCatching { validateDownloadedApk(missingManifest) }.exceptionOrNull() is IOException)
        validateDownloadedApk(apk)
    }
}
