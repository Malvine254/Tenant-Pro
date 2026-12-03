package com.tenantpro.app.data.api

import okhttp3.Interceptor
import okhttp3.Response

internal object JsonAcceptInterceptor : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        val withAccept = if (request.header("Accept") == null) {
            request.newBuilder().header("Accept", "application/json").build()
        } else {
            request
        }
        return chain.proceed(withAccept)
    }
}
