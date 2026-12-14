import 'package:flutter/material.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'package:ppms_mobile/presentation/forms/login_form.dart';

class SignInScreen extends StatefulWidget {
  const SignInScreen({
    super.key,
    required this.server,
    required this.onSignIn,
    required this.validateServer,
  });

  final String server;
  final String? Function(String?) validateServer;

  final Future<void> Function(
      String server,
      String email,
      String password,
      ) onSignIn;

  @override
  State<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends State<SignInScreen> {
  final _form = GlobalKey<FormState>();

  late final _server = TextEditingController(
    text: widget.server,
  );

  final _email = TextEditingController();
  final _password = TextEditingController();

  bool _busy = false;
  bool _showPassword = false;
  String? _error;

  @override
  void dispose() {
    _server.dispose();
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  void _togglePassword() {
    setState(() {
      _showPassword = !_showPassword;
    });
  }

  Future<void> _submit() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) {
      return;
    }

    FocusScope.of(context).unfocus();

    setState(() {
      _error = null;
      _busy = true;
    });

    try {
      await widget.onSignIn(
        _server.text.trim(),
        _email.text.trim(),
        _password.text,
      );
    } on PpmsFailure catch (error) {
      if (mounted) {
        setState(() => _error = error.message);
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _error =
          'PPMS could not complete sign-in on this device.';
        });
      }
    } finally {
      if (mounted) {
        setState(() => _busy = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.symmetric(
              horizontal: 24,
              vertical: 32,
            ),
            child: ConstrainedBox(
              constraints: const BoxConstraints(
                maxWidth: 420,
              ),
              child: LoginForm(
                formKey: _form,
                serverController: _server,
                emailController: _email,
                passwordController: _password,
                validateServer: widget.validateServer,
                onSubmit: _submit,
                onTogglePassword: _togglePassword,
                isBusy: _busy,
                showPassword: _showPassword,
                error: _error,
              ),
            ),
          ),
        ),
      ),
    );
  }
}