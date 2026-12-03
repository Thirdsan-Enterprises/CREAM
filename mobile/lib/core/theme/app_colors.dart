import 'package:flutter/material.dart';

import '../brand.dart';

/// The brand palette. The names come from Cream (CLAUDE.md section 2) and
/// mean the same role in every brand:
///   charcoal  dark background      cream/creamDark  light surfaces
///   gold      accent for actions and highlights
/// Moon Rays: night blue with a warm moon gold (see assets/branding/moonrays).
class AppColors {
  AppColors._();

  static const charcoal = isMoonRays ? Color(0xFF121A2B) : Color(0xFF1A1A1A);
  static const black = isMoonRays ? Color(0xFF0A0F1A) : Color(0xFF000000);
  static const cream = isMoonRays ? Color(0xFFF6F3EC) : Color(0xFFF7F3EC);
  static const creamDark = isMoonRays ? Color(0xFFE8E2D3) : Color(0xFFEFE7D8);
  static const gold = isMoonRays ? Color(0xFFF2B33D) : Color(0xFFC9A15C);
  static const goldLight = isMoonRays ? Color(0xFFF7C96B) : Color(0xFFD4AF6A);

  static const white = Color(0xFFFFFFFF);

  static const success = Color(0xFF3F8A5B);
  static const danger = Color(0xFFB3432E);
}
