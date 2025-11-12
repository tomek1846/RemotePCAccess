package pl.tomekf1846.Agent.Panel.UI.Window;

import javax.swing.SwingUtilities;
import java.awt.Component;
import java.awt.Cursor;
import java.awt.Dimension;
import java.awt.Point;
import java.awt.Rectangle;
import java.awt.event.MouseAdapter;
import java.awt.event.MouseEvent;
import java.awt.event.MouseMotionAdapter;
import java.util.Objects;
import java.util.function.BooleanSupplier;

/**
 * Adds resize affordances to an undecorated window by emulating the Windows-style
 * resize zones around the window border.
 */
final class WindowResizer {
    private static final int BORDER_DRAG_THICKNESS = 8;
    private static final int MIN_DRAG = 5;

    private final java.awt.Window window;
    private BooleanSupplier resizeEnabledSupplier = () -> true;

    private Dimension minimumSize;
    private Dimension maximumSize;

    private int dragCursor;
    private Point dragOffset;
    private Rectangle originalBounds;

    WindowResizer(java.awt.Window window) {
        this.window = Objects.requireNonNull(window, "window");
        this.minimumSize = window.getMinimumSize();
        this.maximumSize = window.getMaximumSize();
    }

    void setResizeEnabledSupplier(BooleanSupplier supplier) {
        this.resizeEnabledSupplier = supplier != null ? supplier : () -> true;
    }

    void setMinimumSize(Dimension minimumSize) {
        if (minimumSize != null) {
            this.minimumSize = minimumSize;
        }
    }

    void setMaximumSize(Dimension maximumSize) {
        if (maximumSize != null) {
            this.maximumSize = maximumSize;
        }
    }

    void install(Component component) {
        Component target = component != null ? component : window;

        target.addMouseListener(new MouseAdapter() {
            @Override
            public void mousePressed(MouseEvent e) {
                if (!resizeEnabledSupplier.getAsBoolean()) {
                    return;
                }
                dragCursor = getCursor(e);
                dragOffset = convertPoint(e);
                originalBounds = window.getBounds();
            }

            @Override
            public void mouseReleased(MouseEvent e) {
                dragCursor = Cursor.DEFAULT_CURSOR;
                dragOffset = null;
                originalBounds = null;
                window.setCursor(Cursor.getDefaultCursor());
            }
        });

        target.addMouseMotionListener(new MouseMotionAdapter() {
            @Override
            public void mouseMoved(MouseEvent e) {
                if (!resizeEnabledSupplier.getAsBoolean()) {
                    window.setCursor(Cursor.getDefaultCursor());
                    return;
                }
                int cursor = getCursor(e);
                if (cursor == Cursor.DEFAULT_CURSOR) {
                    window.setCursor(Cursor.getDefaultCursor());
                } else {
                    window.setCursor(Cursor.getPredefinedCursor(cursor));
                }
            }

            @Override
            public void mouseDragged(MouseEvent e) {
                if (!resizeEnabledSupplier.getAsBoolean() || dragOffset == null || originalBounds == null) {
                    return;
                }

                Point current = convertPoint(e);
                Rectangle bounds = new Rectangle(originalBounds);

                if (dragCursor == Cursor.W_RESIZE_CURSOR || dragCursor == Cursor.SW_RESIZE_CURSOR || dragCursor == Cursor.NW_RESIZE_CURSOR) {
                    int deltaX = current.x - dragOffset.x;
                    resizeWest(bounds, deltaX);
                }
                if (dragCursor == Cursor.E_RESIZE_CURSOR || dragCursor == Cursor.SE_RESIZE_CURSOR || dragCursor == Cursor.NE_RESIZE_CURSOR) {
                    int deltaX = current.x - dragOffset.x;
                    resizeEast(bounds, deltaX);
                }
                if (dragCursor == Cursor.N_RESIZE_CURSOR || dragCursor == Cursor.NE_RESIZE_CURSOR || dragCursor == Cursor.NW_RESIZE_CURSOR) {
                    int deltaY = current.y - dragOffset.y;
                    resizeNorth(bounds, deltaY);
                }
                if (dragCursor == Cursor.S_RESIZE_CURSOR || dragCursor == Cursor.SE_RESIZE_CURSOR || dragCursor == Cursor.SW_RESIZE_CURSOR) {
                    int deltaY = current.y - dragOffset.y;
                    resizeSouth(bounds, deltaY);
                }

                window.setBounds(bounds);
            }
        });
    }

    private Point convertPoint(MouseEvent e) {
        Component source = e.getComponent();
        return SwingUtilities.convertPoint(source, e.getPoint(), window);
    }

    private int getCursor(MouseEvent e) {
        Component source = e.getComponent();
        Point pt = SwingUtilities.convertPoint(source, e.getPoint(), window);
        int x = pt.x;
        int y = pt.y;
        int width = window.getWidth();
        int height = window.getHeight();

        int cursor = Cursor.DEFAULT_CURSOR;

        boolean left = x < BORDER_DRAG_THICKNESS;
        boolean right = x > width - BORDER_DRAG_THICKNESS;
        boolean top = y < BORDER_DRAG_THICKNESS;
        boolean bottom = y > height - BORDER_DRAG_THICKNESS;

        if (left && top) {
            cursor = Cursor.NW_RESIZE_CURSOR;
        } else if (left && bottom) {
            cursor = Cursor.SW_RESIZE_CURSOR;
        } else if (right && top) {
            cursor = Cursor.NE_RESIZE_CURSOR;
        } else if (right && bottom) {
            cursor = Cursor.SE_RESIZE_CURSOR;
        } else if (left) {
            cursor = Cursor.W_RESIZE_CURSOR;
        } else if (right) {
            cursor = Cursor.E_RESIZE_CURSOR;
        } else if (top) {
            cursor = Cursor.N_RESIZE_CURSOR;
        } else if (bottom) {
            cursor = Cursor.S_RESIZE_CURSOR;
        }

        return cursor;
    }

    private void resizeWest(Rectangle bounds, int deltaX) {
        if (deltaX == 0) {
            return;
        }
        int newX = bounds.x + deltaX;
        int newWidth = bounds.width - deltaX;
        if (newWidth < minimumSize.width) {
            newX = bounds.x + (bounds.width - minimumSize.width);
            newWidth = minimumSize.width;
        } else if (maximumSize.width > 0 && newWidth > maximumSize.width) {
            newX = bounds.x + (bounds.width - maximumSize.width);
            newWidth = maximumSize.width;
        }
        if (Math.abs(bounds.x - newX) > MIN_DRAG || newWidth != bounds.width) {
            bounds.x = newX;
            bounds.width = newWidth;
        }
    }

    private void resizeEast(Rectangle bounds, int deltaX) {
        int newWidth = bounds.width + deltaX;
        if (newWidth < minimumSize.width) {
            newWidth = minimumSize.width;
        } else if (maximumSize.width > 0 && newWidth > maximumSize.width) {
            newWidth = maximumSize.width;
        }
        bounds.width = newWidth;
    }

    private void resizeNorth(Rectangle bounds, int deltaY) {
        if (deltaY == 0) {
            return;
        }
        int newY = bounds.y + deltaY;
        int newHeight = bounds.height - deltaY;
        if (newHeight < minimumSize.height) {
            newY = bounds.y + (bounds.height - minimumSize.height);
            newHeight = minimumSize.height;
        } else if (maximumSize.height > 0 && newHeight > maximumSize.height) {
            newY = bounds.y + (bounds.height - maximumSize.height);
            newHeight = maximumSize.height;
        }
        if (Math.abs(bounds.y - newY) > MIN_DRAG || newHeight != bounds.height) {
            bounds.y = newY;
            bounds.height = newHeight;
        }
    }

    private void resizeSouth(Rectangle bounds, int deltaY) {
        int newHeight = bounds.height + deltaY;
        if (newHeight < minimumSize.height) {
            newHeight = minimumSize.height;
        } else if (maximumSize.height > 0 && newHeight > maximumSize.height) {
            newHeight = maximumSize.height;
        }
        bounds.height = newHeight;
    }
}
