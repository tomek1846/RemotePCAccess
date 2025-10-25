package pl.tomekf1846.Agent.Launcher;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.OutputStream;
import java.nio.charset.StandardCharsets;

/**
 * OutputStream implementation that mirrors console output to a Swing window
 * while still delegating to the original stream.
 */
final class ConsoleOutputStream extends OutputStream {
    private final ConsoleWindow window;
    private final OutputStream delegate;
    private final ByteArrayOutputStream buffer = new ByteArrayOutputStream(256);

    ConsoleOutputStream(ConsoleWindow window, OutputStream delegate) {
        this.window = window;
        this.delegate = delegate;
    }

    @Override
    public synchronized void write(int b) throws IOException {
        if (delegate != null) {
            delegate.write(b);
        }
        if (b == '\r') {
            return;
        }
        if (b == '\n') {
            flushBuffer();
        } else {
            buffer.write(b);
        }
    }

    @Override
    public synchronized void write(byte[] b, int off, int len) throws IOException {
        if (delegate != null) {
            delegate.write(b, off, len);
        }
        for (int i = off; i < off + len; i++) {
            int value = b[i];
            if (value == '\r') {
                continue;
            }
            if (value == '\n') {
                flushBuffer();
            } else {
                buffer.write(value);
            }
        }
    }

    @Override
    public synchronized void flush() throws IOException {
        if (delegate != null) {
            delegate.flush();
        }
        flushBuffer();
    }

    @Override
    public synchronized void close() throws IOException {
        flush();
    }

    private void flushBuffer() {
        if (buffer.size() == 0) {
            return;
        }
        String text = buffer.toString(StandardCharsets.UTF_8);
        buffer.reset();
        window.append(text + System.lineSeparator());
    }
}
