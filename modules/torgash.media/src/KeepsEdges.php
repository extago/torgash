<?php

namespace Torgash\Media;

/**
 * A model whose pictures are drawn as they were made, edge to edge — a
 * banner. The media setting "trim borders" is for product photos on a
 * white background; on a banner it cut the designed margin off the stored
 * original, for good. A model implementing this is never trimmed, whatever
 * the setting says.
 */
interface KeepsEdges {}
