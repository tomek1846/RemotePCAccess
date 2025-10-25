package pl.tomekf1846.Agent.Launcher;

import javax.swing.JFrame;
import javax.swing.JScrollPane;
import javax.swing.JTextArea;
import javax.swing.SwingUtilities;
import javax.swing.WindowConstants;
import java.awt.BorderLayout;
import java.awt.Font;
import java.awt.Image;
import java.awt.event.WindowAdapter;
import java.awt.event.WindowEvent;

/**
 * Simple Swing window that displays the agent logs in real time.
 */
final class ConsoleWindow extends JFrame {
    private final JTextArea textArea;
    private transient Runnable onClosed;

    ConsoleWindow() {
        super("RemoteAccesor Agent Console");
        setDefaultCloseOperation(WindowConstants.DISPOSE_ON_CLOSE);
        textArea = new JTextArea();
        textArea.setEditable(false);
        textArea.setFont(new Font(Font.MONOSPACED, Font.PLAIN, 12));
        setLayout(new BorderLayout());
        add(new JScrollPane(textArea), BorderLayout.CENTER);
        setSize(900, 480);
        setLocationRelativeTo(null);
        addWindowListener(new WindowAdapter() {
            @Override
            public void windowClosed(WindowEvent e) {
                if (onClosed != null) {
                    onClosed.run();
                }
            }
        });
    }

    void setWindowIcon(Image image) {
        if (image != null) {
            setIconImage(image);
        }
    }

    void append(String text) {
        if (text == null || text.isEmpty()) {
            return;
        }
        SwingUtilities.invokeLater(() -> {
            textArea.append(text);
            textArea.setCaretPosition(textArea.getDocument().getLength());
        });
    }

    void setOnClosed(Runnable onClosed) {
        this.onClosed = onClosed;
    }
}
