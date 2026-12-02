package com.ecommerce.inventory.grpc;

import io.grpc.ForwardingServerCall;
import io.grpc.ForwardingServerCallListener;
import io.grpc.Metadata;
import io.grpc.ServerCall;
import io.grpc.ServerCallHandler;
import io.grpc.ServerInterceptor;
import io.grpc.Status;
import io.micrometer.core.instrument.MeterRegistry;
import io.micrometer.core.instrument.Timer;
import java.time.Duration;
import java.util.UUID;
import java.util.concurrent.TimeUnit;
import java.util.function.Supplier;
import java.util.regex.Pattern;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.slf4j.MDC;
import org.springframework.grpc.server.GlobalServerInterceptor;
import org.springframework.stereotype.Component;

@Component
@GlobalServerInterceptor
public class CorrelationIdInterceptor implements ServerInterceptor {

    static final Metadata.Key<String> HEADER = Metadata.Key.of("x-correlation-id", Metadata.ASCII_STRING_MARSHALLER);
    static final String MDC_KEY = "correlation_id";

    private static final Pattern VALID = Pattern.compile("[A-Za-z0-9-]{8,64}");
    private static final Logger log = LoggerFactory.getLogger(CorrelationIdInterceptor.class);

    private final MeterRegistry registry;

    public CorrelationIdInterceptor(MeterRegistry registry) {
        this.registry = registry;
    }

    @Override
    public <Q, R> ServerCall.Listener<Q> interceptCall(ServerCall<Q, R> call, Metadata headers, ServerCallHandler<Q, R> next) {
        String incoming = headers.get(HEADER);
        String id = incoming != null && VALID.matcher(incoming).matches() ? incoming : UUID.randomUUID().toString();
        String method = call.getMethodDescriptor().getBareMethodName();
        long started = System.nanoTime();

        ServerCall<Q, R> logged = new ForwardingServerCall.SimpleForwardingServerCall<>(call) {
            @Override
            public void close(Status status, Metadata trailers) {
                long elapsed = System.nanoTime() - started;
                Timer.builder("inventory.grpc.server.calls")
                        .description("gRPC calls handled by the inventory service")
                        .tag("method", method)
                        .tag("status", status.getCode().name())
                        .serviceLevelObjectives(Duration.ofMillis(5), Duration.ofMillis(10), Duration.ofMillis(25),
                                Duration.ofMillis(50), Duration.ofMillis(100), Duration.ofMillis(250),
                                Duration.ofMillis(500), Duration.ofSeconds(1))
                        .register(registry)
                        .record(elapsed, TimeUnit.NANOSECONDS);
                run(id, () -> log.info("grpc {} {} {}ms", method, status.getCode(), elapsed / 1_000_000));
                super.close(status, trailers);
            }
        };

        ServerCall.Listener<Q> listener = call(id, () -> next.startCall(logged, headers));

        return new ForwardingServerCallListener.SimpleForwardingServerCallListener<>(listener) {
            @Override
            public void onMessage(Q message) {
                run(id, () -> super.onMessage(message));
            }

            @Override
            public void onHalfClose() {
                run(id, super::onHalfClose);
            }

            @Override
            public void onCancel() {
                run(id, super::onCancel);
            }

            @Override
            public void onComplete() {
                run(id, super::onComplete);
            }

            @Override
            public void onReady() {
                run(id, super::onReady);
            }
        };
    }

    private static void run(String id, Runnable action) {
        call(id, () -> {
            action.run();
            return null;
        });
    }

    private static <T> T call(String id, Supplier<T> action) {
        String previous = MDC.get(MDC_KEY);
        MDC.put(MDC_KEY, id);
        try {
            return action.get();
        } finally {
            if (previous == null) {
                MDC.remove(MDC_KEY);
            } else {
                MDC.put(MDC_KEY, previous);
            }
        }
    }
}
