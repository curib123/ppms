import 'package:flutter/material.dart';

void main() {
  runApp(const PpmsApp());
}

class PpmsApp extends StatelessWidget {
  const PpmsApp({super.key});

  @override
  Widget build(BuildContext context) {
    return const MaterialApp(
      title: 'PPMS Mobile',
      debugShowCheckedModeBanner: false,
      home: Scaffold(
        body: SafeArea(child: Center(child: Text('PPMS Mobile'))),
      ),
    );
  }
}
