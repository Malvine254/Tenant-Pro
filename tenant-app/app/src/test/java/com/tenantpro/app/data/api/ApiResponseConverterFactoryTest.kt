package com.tenantpro.app.data.api

import com.google.gson.GsonBuilder
import com.google.gson.JsonIOException
import com.tenantpro.app.data.model.AppUpdateInfo
import com.tenantpro.app.data.model.AuthResponse
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import retrofit2.Retrofit

class ApiResponseConverterFactoryTest {
    private val converter = ApiResponseConverterFactory(GsonBuilder().setLenient().create())
        .responseBodyConverter(
            AppUpdateInfo::class.java,
            emptyArray(),
            Retrofit.Builder().baseUrl("https://example.com/").build()
        )

    @Test
    fun `html verification page reports a useful error instead of a json parsing error`() {
        val error = runCatching {
            converter.convert("<!DOCTYPE html><html>Verification</html>".toResponseBody("text/html".toMediaType()))
        }.exceptionOrNull()

        assertTrue(error is UnexpectedApiResponseException)
        assertEquals(
            "The server returned a web page instead of API data. Please contact support.",
            ApiErrorMapper.fromThrowable(error!!)
        )
    }

    @Test
    fun `direct and enveloped update responses remain supported`() {
        val direct = converter.convert("""{"available":true,"version_code":8}""".toResponseBody()) as AppUpdateInfo
        val enveloped = converter.convert(
            """{"success":true,"data":{"available":true,"version_code":9}}""".toResponseBody()
        ) as AppUpdateInfo

        assertEquals(8, direct.versionCode)
        assertEquals(9, enveloped.versionCode)
    }

    @Test
    fun `malformed json errors do not expose parser details`() {
        assertEquals(
            "The server returned an invalid response. Please contact support.",
            ApiErrorMapper.fromThrowable(JsonIOException("JSON document was not fully consumed"))
        )
    }

    @Test
    fun `login response with a string instead of an object reports a server error`() {
        val authConverter = ApiResponseConverterFactory(GsonBuilder().setLenient().create())
            .responseBodyConverter(
                AuthResponse::class.java,
                emptyArray(),
                Retrofit.Builder().baseUrl("https://example.com/").build()
            )
        val error = runCatching { authConverter.convert(""""unexpected response"""".toResponseBody()) }.exceptionOrNull()
        assertTrue(error != null)
        assertEquals(
            "The server returned an invalid response. Please contact support.",
            ApiErrorMapper.fromThrowable(error!!)
        )
    }
}
