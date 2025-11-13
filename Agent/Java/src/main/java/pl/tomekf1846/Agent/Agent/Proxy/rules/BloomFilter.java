package pl.tomekf1846.Agent.Agent.Proxy.rules;

import java.nio.charset.StandardCharsets;
import java.util.BitSet;

final class BloomFilter {
    private final BitSet bits;
    private final int size;
    private final int hashFunctions;

    BloomFilter(int expectedItems, double falsePositiveProbability) {
        double ln2 = Math.log(2);
        int m = (int) Math.ceil(-(expectedItems * Math.log(falsePositiveProbability)) / (ln2 * ln2));
        this.size = Math.max(1024, m);
        this.bits = new BitSet(size);
        this.hashFunctions = Math.max(3, (int) Math.round((size / (double) expectedItems) * ln2));
    }

    public void add(String value) {
        if (value == null || value.isEmpty()) {
            return;
        }
        byte[] bytes = value.getBytes(StandardCharsets.UTF_8);
        for (int i = 0; i < hashFunctions; i++) {
            int hash = hash(bytes, i);
            bits.set(Math.floorMod(hash, size));
        }
    }

    public boolean mightContain(String value) {
        if (value == null || value.isEmpty()) {
            return false;
        }
        byte[] bytes = value.getBytes(StandardCharsets.UTF_8);
        for (int i = 0; i < hashFunctions; i++) {
            int hash = hash(bytes, i);
            if (!bits.get(Math.floorMod(hash, size))) {
                return false;
            }
        }
        return true;
    }

    private static int hash(byte[] bytes, int seed) {
        int h1 = 0x9747b28c ^ seed;
        int length = bytes.length;
        int roundedEnd = (length & 0xfffffffc);

        for (int i = 0; i < roundedEnd; i += 4) {
            int k1 = ((bytes[i] & 0xff)) | ((bytes[i + 1] & 0xff) << 8)
                    | ((bytes[i + 2] & 0xff) << 16) | ((bytes[i + 3] & 0xff) << 24);
            k1 *= 0xcc9e2d51;
            k1 = Integer.rotateLeft(k1, 15);
            k1 *= 0x1b873593;

            h1 ^= k1;
            h1 = Integer.rotateLeft(h1, 13);
            h1 = h1 * 5 + 0xe6546b64;
        }

        int k1 = 0;
        int tail = length & 0x03;
        if (tail == 3) {
            k1 = (bytes[roundedEnd + 2] & 0xff) << 16;
        }
        if (tail >= 2) {
            k1 |= (bytes[roundedEnd + 1] & 0xff) << 8;
        }
        if (tail >= 1) {
            k1 |= bytes[roundedEnd] & 0xff;
            k1 *= 0xcc9e2d51;
            k1 = Integer.rotateLeft(k1, 15);
            k1 *= 0x1b873593;
            h1 ^= k1;
        }

        h1 ^= length;
        h1 ^= (h1 >>> 16);
        h1 *= 0x85ebca6b;
        h1 ^= (h1 >>> 13);
        h1 *= 0xc2b2ae35;
        h1 ^= (h1 >>> 16);
        return h1;
    }
}
