package com.tenantpro.app.data.api

import com.google.gson.Gson
import kotlinx.coroutines.runBlocking
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Test
import retrofit2.Retrofit

class JsonAcceptInterceptorTest {
    @Test
    fun `Retrofit requests ask for JSON while photo requests accept images`() = runBlocking {
        val accepted = mutableListOf<String?>()
        val client = OkHttpClient.Builder()
            .addInterceptor(JsonAcceptInterceptor)
            .addInterceptor { chain ->
                val request = chain.request()
                accepted.add(request.header("Accept"))
                Response.Builder().request(request).protocol(Protocol.HTTP_1_1)
                    .code(200).message("OK").body("{}".toResponseBody()).build()
            }.build()

        val service = Retrofit.Builder()
            .baseUrl("https://example.test/api/")
            .client(client)
            .addConverterFactory(ApiResponseConverterFactory(Gson()))
            .build().create(ApiService::class.java)
        service.getLatestVersion()
        service.getMaintenancePhoto("request", 1).body()?.close()
        service.getInspectionPhoto("inspection", 1).body()?.close()

        assertEquals(listOf("application/json", "image/*", "image/*"), accepted)
    }
}
